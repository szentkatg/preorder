<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\ErpPartnerPool;
use App\Models\Brand;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerPool;
use App\Models\PartnerPoolSyncState;
use App\Models\User;
use App\Services\Imports\PartnerPoolAddressBrandUpdater;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PartnerPoolAddressBrandUpdateTest extends TestCase
{
    use RefreshDatabase;

    private string $batch;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8))]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $this->batch = (string) Str::uuid();
        PartnerPoolSyncState::findOrFail(1)->update(['active_batch_id' => $this->batch]);
        foreach (['OLD', 'HT', 'DEV'] as $code) {
            Brand::create(['code' => $code, 'name' => $code, 'active' => true]);
        }
    }

    private function address(string $code = 'P001', string $addrid = '00012'): PartnerAddress
    {
        $partner = Partner::firstOrCreate(['erp_partner_code' => $code], ['name' => $code, 'active' => true]);
        $address = $partner->addresses()->create(['addrid' => $addrid, 'name' => 'Cím '.$addrid, 'active' => true]);
        $address->brands()->sync(Brand::where('code', 'OLD')->pluck('id'));

        return $address;
    }

    private function pool(PartnerAddress $address, mixed $brands = ['HT'], array $extra = []): PartnerPool
    {
        return PartnerPool::create(array_replace([
            'batch_id' => $this->batch, 'row_key' => hash('sha256', Str::uuid()),
            'erp_partner_code' => $address->partner->erp_partner_code, 'partner_name' => 'ERP',
            'partner_type' => 'customer', 'partner_active' => true, 'addrid' => $address->addrid,
            'address_name' => 'ERP cím', 'address_active' => true, 'brand_codes' => $brands,
            'source_extracted_at' => now(),
        ], $extra));
    }

    private function update(array $rows, ?string $token = null): array
    {
        $ids = array_map(fn ($row) => $row->id, $rows);

        return app(PartnerPoolAddressBrandUpdater::class)->update($ids, $this->batch,
            $token ?? PartnerPoolAddressBrandUpdater::selectionToken($ids, $this->batch));
    }

    public function test_replaces_only_selected_address_brands_without_changing_other_data(): void
    {
        $selected = $this->address();
        $samePartner = $this->address('P001', '00013');
        $otherPartner = $this->address('P002', '00012');
        $row = $this->pool($selected, ['ht', ' DEV ', 'HT']);
        $this->pool($samePartner);
        $this->pool($otherPartner);
        $before = [];
        foreach (['partners', 'partner_addresses', 'partnerpool', 'orders', 'order_items', 'partner_users'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $result = $this->update([$row]);
        $this->assertSame(1, $result['updated']);
        $this->assertEqualsCanonicalizing(['HT', 'DEV'], $selected->brands()->pluck('code')->all());
        $this->assertSame(['OLD'], $samePartner->brands()->pluck('code')->all());
        $this->assertSame(['OLD'], $otherPartner->brands()->pluck('code')->all());
        foreach ($before as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson());
        }
        $this->assertSame(1, $this->update([$row])['unchanged']);
    }

    public function test_skips_missing_addresses_empty_lists_and_inactive_or_supplier_sources(): void
    {
        $rows = [];
        foreach ([['brand_codes' => null], ['brand_codes' => []], ['partner_active' => false],
            ['address_active' => false], ['partner_type' => 'supplier'], ['addrid' => 'MISSING']] as $i => $extra) {
            $address = $this->address('P001', (string) $i);
            $rows[] = $this->pool($address, ['HT'], $extra);
        }
        $result = $this->update($rows);
        $this->assertSame(['selected' => 6, 'updated' => 0, 'unchanged' => 0,
            'missing_address' => 1, 'empty_source' => 2, 'inactive_source' => 3], $result);
        $this->assertSame(6, DB::table('partner_address_brand')->where('brand_id', Brand::where('code', 'OLD')->value('id'))->count());
        $this->assertDatabaseCount('partner_addresses', 6);
    }

    public function test_unknown_inactive_malformed_or_ambiguous_brand_rolls_back_the_whole_selection(): void
    {
        $first = $this->address();
        $second = $this->address('P001', '00013');
        $one = $this->pool($first);
        $two = $this->pool($second);
        Brand::create(['code' => 'OFF', 'name' => 'Inactive', 'active' => false]);
        Brand::create(['code' => ' HT', 'name' => 'Ambiguous', 'active' => true]);
        foreach ([['UNKNOWN'], ['OFF'], [17], ['bad' => 'DEV'], ['HT']] as $brands) {
            $one->update(['brand_codes' => ['DEV']]);
            $two->update(['brand_codes' => $brands]);
            try {
                $this->update([$one, $two]);
                $this->fail('Invalid brand list accepted');
            } catch (DomainException) {
                $this->assertSame(['OLD'], $first->brands()->pluck('code')->all());
                $this->assertSame(['OLD'], $second->brands()->pluck('code')->all());
            }
        }
    }

    public function test_duplicate_source_pair_rolls_back_preceding_updates(): void
    {
        $first = $this->address();
        $second = $this->address('P001', '00013');
        $one = $this->pool($first);
        $two = $this->pool($second);
        $this->pool($second, ['DEV']);
        try {
            $this->update([$one, $two]);
            $this->fail('Ambiguous source accepted');
        } catch (DomainException) {
            $this->assertSame(['OLD'], $first->brands()->pluck('code')->all());
            $this->assertSame(['OLD'], $second->brands()->pluck('code')->all());
        }
    }

    public function test_normalized_pair_matching_keeps_leading_zeroes(): void
    {
        $selected = $this->address('P0001', '00012');
        $other = $this->address('P0001', '12');
        $row = $this->pool($selected, ['HT'], ['erp_partner_code' => ' p0001 ', 'addrid' => ' 00012 ']);
        $this->assertSame(1, $this->update([$row])['updated']);
        $this->assertSame(['HT'], $selected->brands()->pluck('code')->all());
        $this->assertSame(['OLD'], $other->brands()->pluck('code')->all());
    }

    public function test_changed_selection_deleted_source_and_new_snapshot_are_rejected(): void
    {
        $address = $this->address();
        $row = $this->pool($address);
        $other = $this->pool($this->address('P002', '00013'));
        try {
            $this->update([$other], PartnerPoolAddressBrandUpdater::selectionToken([$row->id], $this->batch));
            $this->fail('Changed selection accepted');
        } catch (DomainException) {
            $this->assertSame(['OLD'], $address->brands()->pluck('code')->all());
        }
        $other->delete();
        try {
            $this->update([$row, $other]);
            $this->fail('Missing selected pool row accepted');
        } catch (DomainException) {
            $this->assertSame(['OLD'], $address->brands()->pluck('code')->all());
        }
        PartnerPoolSyncState::findOrFail(1)->update(['active_batch_id' => (string) Str::uuid()]);
        $this->expectException(DomainException::class);
        $this->update([$row]);
    }

    public function test_each_native_permission_is_required_in_ui_and_service(): void
    {
        $row = $this->pool($this->address());
        $permissions = ['View:ErpPartnerPool', 'Import:PartnerPool', 'ViewAny:PartnerAddress', 'Update:PartnerAddress'];
        foreach (array_slice($permissions, 1) as $missing) {
            $user = User::factory()->create();
            foreach (array_diff($permissions, [$missing]) as $permission) {
                $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }
            $this->actingAs($user);
            Livewire::test(ErpPartnerPool::class)->assertTableBulkActionHidden('updateBrandsFromPool');
            try {
                $this->update([$row]);
                $this->fail('Missing permission accepted');
            } catch (AuthorizationException) {
                $this->assertDatabaseCount('partner_address_brand', 1);
            }
        }
        $this->actingAs(User::factory()->create());
        $this->expectException(AuthorizationException::class);
        $this->update([$row]);
    }

    public function test_authorized_bulk_action_requires_confirmation_preserves_filters_and_creates_no_user(): void
    {
        $address = $this->address();
        $row = $this->pool($address);
        $user = User::factory()->create();
        foreach (['View:ErpPartnerPool', 'Import:PartnerPool', 'ViewAny:PartnerAddress', 'Update:PartnerAddress'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        $page = Livewire::test(ErpPartnerPool::class)->searchTable('P001')
            ->mountTableBulkAction('updateBrandsFromPool', [$row]);
        $page->callMountedTableBulkAction()->assertHasTableBulkActionErrors(['confirmed']);
        $this->assertSame(['OLD'], $address->brands()->pluck('code')->all());
        $page->setTableBulkActionData(['confirmed' => true])->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors()
            ->assertSet('tableSearch', 'P001')->assertDispatched('deselectAllTableRecords');
        $this->assertSame(['HT'], $address->brands()->pluck('code')->all());
        $this->assertDatabaseCount('partner_users', 0);
    }

    public function test_select_all_respects_representative_filter_and_deselected_rows_across_pages(): void
    {
        foreach (range(1, 52) as $i) {
            $addresses[] = $address = $this->address('P001', 'MATCH-'.$i);
            $rows[] = $this->pool($address, ['HT'], ['sales_rep_erp_partner_code' => 'REP-A']);
        }
        $outside = $this->address('P001', 'OUTSIDE');
        $this->pool($outside, ['HT'], ['sales_rep_erp_partner_code' => 'REP-B']);
        Livewire::test(ErpPartnerPool::class)->set('tableRecordsPerPage', 50)
            ->filterTable('sales_rep_erp_partner_code', ['REP-A'])
            ->set('isTrackingDeselectedTableRecords', true)->set('deselectedTableRecords', [(string) $rows[0]->id])
            ->mountTableBulkAction('updateBrandsFromPool', [])->setTableBulkActionData(['confirmed' => true])
            ->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();
        $this->assertSame(51, PartnerAddress::whereHas('brands', fn ($query) => $query->where('code', 'HT'))->count());
        $this->assertSame(['OLD'], $outside->brands()->pluck('code')->all());
        $this->assertSame(['OLD'], $addresses[0]->brands()->pluck('code')->all());
    }

    public function test_bulk_action_keeps_modal_open_after_snapshot_change_and_cancel_changes_nothing(): void
    {
        $address = $this->address();
        $row = $this->pool($address);
        $page = Livewire::test(ErpPartnerPool::class)->mountTableBulkAction('updateBrandsFromPool', [$row]);
        $page->setTableBulkActionData(['confirmed' => true])->call('unmountAction');
        $this->assertSame(['OLD'], $address->brands()->pluck('code')->all());
        $page->mountTableBulkAction('updateBrandsFromPool', [$row]);
        PartnerPoolSyncState::findOrFail(1)->update(['active_batch_id' => (string) Str::uuid()]);
        $page->setTableBulkActionData(['confirmed' => true])->callMountedTableBulkAction()
            ->assertTableBulkActionMounted('updateBrandsFromPool');
        $this->assertSame(['OLD'], $address->brands()->pluck('code')->all());
    }
}

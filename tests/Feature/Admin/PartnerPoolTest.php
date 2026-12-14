<?php

namespace Tests\Feature\Admin;

use App\Exports\AdminTableExport;
use App\Filament\Pages\ErpPartnerPool;
use App\Filament\Resources\PartnerAddresses\Pages\EditPartnerAddress;
use App\Filament\Resources\PartnerUsers\Pages\EditPartnerUser;
use App\Models\AdminUiPreference;
use App\Models\Brand;
use App\Models\Currency;
use App\Models\Language;
use App\Models\OrderSheetType;
use App\Models\OrderType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerPool;
use App\Models\PartnerPoolSyncState;
use App\Models\PartnerUser;
use App\Models\PriceList;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Imports\PartnerPoolImporter;
use Filament\Facades\Filament;
use Filament\Tables\Enums\RecordActionsPosition;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PartnerPoolTest extends TestCase
{
    use RefreshDatabase;

    private string $batch;

    private array $input;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $this->batch = (string) Str::uuid();
        PartnerPoolSyncState::findOrFail(1)->update(['active_batch_id' => $this->batch, 'synced_at' => now(), 'row_count' => 1, 'partner_count' => 1]);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $language = Language::create(['code' => 'HU', 'name' => 'Magyar', 'active' => true]);
        $list = PriceList::create(['code' => 'POOL-HU', 'name' => 'Nagyker', 'type' => 'wholesale', 'currency_id' => $currency->id, 'active' => true]);
        $brand = Brand::create(['code' => 'HT', 'name' => 'Heavy Tools', 'active' => true]);
        $sheet = OrderSheetType::create(['code' => 'B', 'name' => 'Táska', 'active' => true]);
        $this->input = ['target_type' => 'customer', 'country' => 'hu', 'price_list_id' => $list->id,
            'currency_id' => $currency->id, 'language_id' => $language->id, 'brand_ids' => [$brand->id],
            'order_sheet_type_ids' => [$sheet->id], 'order_type_ids' => [OrderType::where('code', 'VRELO')->value('id')], 'allow_assortment_ordering' => false];
    }

    private function row(array $attributes = []): PartnerPool
    {
        return PartnerPool::create(array_replace(['batch_id' => $this->batch, 'row_key' => hash('sha256', Str::uuid()),
            'erp_partner_code' => 'P000001', 'partner_name' => 'ERP partner', 'short_name' => 'ERP', 'partner_type' => 'both',
            'partner_email' => 'partner@example.invalid', 'partner_phone' => '0012345', 'partner_active' => true,
            'sales_rep_erp_partner_code' => 'P000444', 'addrid' => '000123', 'address_name' => 'ERP üzlet', 'country' => 'HU',
            'zip' => '0123', 'city' => 'Budapest', 'street' => 'Minta utca 1.', 'contact_name' => 'Kapcsolattartó',
            'address_email' => 'bolt@example.invalid', 'address_phone' => '006789', 'address_active' => true,
            'is_default' => true, 'order_type_codes' => ['VRELO'], 'source_extracted_at' => now()], $attributes));
    }

    private function import(PartnerPool $row, array $override = []): array
    {
        return app(PartnerPoolImporter::class)->import($row->id, $this->batch, array_replace($this->input, $override));
    }

    public function test_representative_name_comes_from_the_same_snapshot_without_importing_or_duplicating_rows(): void
    {
        $customer = $this->row();
        $this->row(['erp_partner_code' => 'P000444', 'partner_name' => 'Kovács Anna', 'is_default' => false]);
        $this->row(['erp_partner_code' => 'P000444', 'partner_name' => 'Kovács Anna', 'addrid' => 'REP-2']);
        $this->row(['batch_id' => (string) Str::uuid(), 'erp_partner_code' => 'P000444', 'partner_name' => 'Régi képviselő']);
        Partner::create(['erp_partner_code' => 'P000444', 'name' => 'Korábbi törzsnév', 'active' => true]);

        $page = Livewire::test(ErpPartnerPool::class)->assertSuccessful()
            ->assertTableColumnStateSet('sales_representative_name', 'Kovács Anna', $customer);
        $query = $page->instance()->getTableQueryForExport();
        $this->assertCount(3, $query->get());
        $columns = [$page->instance()->getTable()->getColumn('sales_rep_erp_partner_code'),
            $page->instance()->getTable()->getColumn('sales_representative_name')];
        $export = new AdminTableExport($query, $columns);
        $this->assertSame(['Képviselő ERP-kód', 'Képviselő neve'], $export->headings());
        $this->assertSame(['P000444', 'Kovács Anna'], $export->map($query->findOrFail($customer->id)));
        $this->assertDatabaseCount('partners', 1);
        $this->assertDatabaseCount('partnerpool_import_logs', 0);
    }

    public function test_representative_name_falls_back_to_master_and_handles_unknown_or_blank_codes(): void
    {
        Partner::create(['erp_partner_code' => 'P000444', 'name' => 'Törzsben lévő képviselő', 'active' => true]);
        Partner::create(['erp_partner_code' => '', 'name' => 'Nem képviselő', 'active' => true]);
        $known = $this->row();
        $unknown = $this->row(['erp_partner_code' => 'P000002', 'sales_rep_erp_partner_code' => 'MISSING']);
        $blank = $this->row(['erp_partner_code' => 'P000003', 'sales_rep_erp_partner_code' => '']);
        $null = $this->row(['erp_partner_code' => 'P000004', 'sales_rep_erp_partner_code' => null]);
        $this->row(['batch_id' => (string) Str::uuid(), 'erp_partner_code' => 'MISSING', 'partner_name' => 'Régi, már hiányzó képviselő']);

        Livewire::test(ErpPartnerPool::class)->assertSuccessful()
            ->assertTableColumnStateSet('sales_representative_name', 'Törzsben lévő képviselő', $known)
            ->assertTableColumnStateSet('sales_representative_name', null, $unknown)
            ->assertTableColumnStateSet('sales_representative_name', null, $blank)
            ->assertTableColumnStateSet('sales_representative_name', null, $null);
    }

    public function test_multiple_representatives_can_be_filtered_with_current_snapshot_names_and_master_fallback(): void
    {
        $rep = $this->row(['erp_partner_code' => 'REP-A', 'partner_name' => 'Anna', 'sales_rep_erp_partner_code' => null]);
        $this->row(['erp_partner_code' => 'REP-A', 'partner_name' => 'Anna', 'addrid' => 'REP-A-2', 'sales_rep_erp_partner_code' => null]);
        Partner::create(['erp_partner_code' => 'REP-B', 'name' => 'Béla']);
        $first = $this->row(['erp_partner_code' => 'FIRST', 'sales_rep_erp_partner_code' => 'REP-A']);
        $second = $this->row(['erp_partner_code' => 'SECOND', 'sales_rep_erp_partner_code' => 'REP-B']);
        $unknown = $this->row(['erp_partner_code' => 'THIRD', 'sales_rep_erp_partner_code' => 'REP-C']);
        $unassigned = $this->row(['erp_partner_code' => 'FOURTH', 'sales_rep_erp_partner_code' => '']);
        $stale = $this->row(['batch_id' => (string) Str::uuid(), 'erp_partner_code' => 'OLD', 'sales_rep_erp_partner_code' => 'OLD-REP']);
        $page = Livewire::test(ErpPartnerPool::class)->assertSuccessful();
        $filter = $page->instance()->getTable()->getFilter('sales_rep_erp_partner_code');
        $this->assertTrue($filter->isMultiple());
        $this->assertSame(['REP-A' => 'REP-A — Anna', 'REP-B' => 'REP-B — Béla', 'REP-C' => 'REP-C'], $filter->getOptions());
        $page->filterTable('sales_rep_erp_partner_code', ['REP-A', 'REP-B'])
            ->assertCanSeeTableRecords([$first, $second])
            ->assertCanNotSeeTableRecords([$rep, $unknown, $unassigned, $stale])->assertCountTableRecords(2);
        $page->filterTable('sales_rep_erp_partner_code', ['REP-C'])->assertCanSeeTableRecords([$unknown])->assertCountTableRecords(1);
        $page->removeTableFilter('sales_rep_erp_partner_code')->assertCountTableRecords(6);
    }

    public function test_master_membership_filters_use_partner_code_and_can_be_combined_with_representatives(): void
    {
        $neither = $this->row(['erp_partner_code' => 'NEITHER', 'sales_rep_erp_partner_code' => 'REP-A']);
        $customer = $this->row(['erp_partner_code' => 'CUSTOMER', 'sales_rep_erp_partner_code' => 'REP-A']);
        $supplier = $this->row(['erp_partner_code' => 'SUPPLIER', 'sales_rep_erp_partner_code' => 'REP-B']);
        $both = $this->row(['erp_partner_code' => 'BOTH', 'sales_rep_erp_partner_code' => 'REP-B']);
        // Even inactive master records exist; different names and missing addresses
        // must not change the partner-level membership check.
        foreach ([$customer, $both] as $row) {
            Partner::create(['erp_partner_code' => $row->erp_partner_code, 'name' => 'Different name', 'active' => false]);
        }
        foreach ([$supplier, $both] as $row) {
            Supplier::create(['erp_partner_code' => $row->erp_partner_code, 'name' => 'Different name', 'active' => false]);
        }
        $this->row(['batch_id' => (string) Str::uuid(), 'erp_partner_code' => 'STALE']);
        $page = Livewire::test(ErpPartnerPool::class)->assertCountTableRecords(4);
        $page->filterTable('in_customer_master', false)->assertCanSeeTableRecords([$neither, $supplier])->assertCountTableRecords(2);
        $page->filterTable('in_supplier_master', false)->assertCanSeeTableRecords([$neither])->assertCountTableRecords(1);
        $page->removeTableFilter('in_customer_master')->assertCanSeeTableRecords([$neither, $customer])->assertCountTableRecords(2);
        $page->filterTable('in_supplier_master', true)->assertCanSeeTableRecords([$supplier, $both])->assertCountTableRecords(2);
        $page->filterTable('in_customer_master', true)->assertCanSeeTableRecords([$both])->assertCountTableRecords(1);
        $page->removeTableFilter('in_supplier_master')->assertCanSeeTableRecords([$customer, $both])->assertCountTableRecords(2);
        $page->filterTable('sales_rep_erp_partner_code', ['REP-A'])->assertCanSeeTableRecords([$customer])->assertCountTableRecords(1);
        $page->filterTable('in_customer_master', false)->assertCanSeeTableRecords([$neither])->assertCountTableRecords(1);
    }

    public function test_representative_name_can_be_searched_and_sorted_in_the_table(): void
    {
        $alpha = $this->row(['erp_partner_code' => 'REP-A', 'partner_name' => 'Anna', 'sales_rep_erp_partner_code' => null]);
        $zeta = $this->row(['erp_partner_code' => 'REP-Z', 'partner_name' => 'Zita', 'sales_rep_erp_partner_code' => null]);
        $first = $this->row(['erp_partner_code' => 'P000001', 'sales_rep_erp_partner_code' => 'REP-Z']);
        $second = $this->row(['erp_partner_code' => 'P000002', 'sales_rep_erp_partner_code' => 'REP-A']);

        Livewire::test(ErpPartnerPool::class)->searchTableColumns(['sales_representative_name' => 'Anna'])
            ->assertCanSeeTableRecords([$second])->assertCanNotSeeTableRecords([$first, $alpha, $zeta]);
        session()->flush();
        Livewire::test(ErpPartnerPool::class)->searchTableColumns(['sales_representative_name' => ''])
            ->sortTable('sales_representative_name', 'asc')->assertCanSeeTableRecords([$second, $first], inOrder: true)
            ->sortTable('sales_representative_name', 'desc')->assertCanSeeTableRecords([$first, $second], inOrder: true);
        session()->flush();
        Livewire::test(ErpPartnerPool::class)->searchTable('Zita')->assertCanSeeTableRecords([$first, $zeta])
            ->assertCanNotSeeTableRecords([$second, $alpha]);
    }

    public function test_creates_customer_selected_address_and_initial_partner_account(): void
    {
        $row = $this->row();
        $this->row(['addrid' => '000124', 'address_name' => 'Másik üzlet']);
        $result = $this->import($row);
        $this->assertSame(['partner', 'address', 'partner_user'], $result['created']);
        $this->assertDatabaseHas('partners', ['erp_partner_code' => 'P000001', 'sales_rep_erp_partner_code' => 'P000444']);
        $this->assertDatabaseHas('partner_addresses', ['addrid' => '000123', 'country' => 'HU', 'zip' => '0123']);
        $this->assertDatabaseCount('partner_addresses', 1);
        $this->assertDatabaseCount('partner_address_brand', 1);
        $this->assertDatabaseCount('partner_address_order_sheet_type', 1);
        $this->assertDatabaseCount('partner_users', 1);
        $account = PartnerUser::findOrFail($result['partner_user_id']);
        $this->assertSame($result['partner_id'], $account->partner_id);
        $this->assertSame('partner@example.invalid', $account->email);
        $this->assertSame('Kapcsolattartó', $account->name);
        $this->assertSame(PartnerUser::ROLE_PARTNER_ADMIN, $account->role);
        $this->assertTrue($account->active);
        $this->assertTrue(Hash::check('aa11', $account->password));
        $this->assertNotSame('aa11', $account->getRawOriginal('password'));
        $this->assertSame(['partner', 'address', 'partner_user'], json_decode(DB::table('partnerpool_import_logs')->value('created_records'), true));
        $this->assertDatabaseCount('suppliers', 0);
        $this->assertDatabaseHas('partnerpool_import_logs', ['erp_partner_code' => 'P000001', 'target_type' => 'customer']);
    }

    public function test_suggestions_prefill_the_modal_by_code_and_remain_editable(): void
    {
        $extraBrand = Brand::create(['code' => 'DV', 'name' => 'Másik márka', 'active' => true]);
        $extraSheet = OrderSheetType::create(['code' => 'T', 'name' => 'Textil', 'active' => true]);
        $language = Language::create(['code' => 'EN', 'name' => 'Angol', 'active' => true]);
        $alternative = PriceList::create(['code' => 'ALT', 'name' => 'Másik árlista', 'type' => 'wholesale',
            'currency_id' => $this->input['currency_id'], 'active' => true]);
        $row = $this->row(['price_list_code' => 'pool-hu', 'currency_code' => 'huf', 'language_code' => 'hu',
            'brand_codes' => ['ht', 'DV'], 'order_sheet_type_codes' => ['b', 'T'], 'address_type' => 'Szállítási,Számlázási']);
        $page = Livewire::test(ErpPartnerPool::class)->mountTableAction('importPartner', $row)
            ->assertTableActionDataSet(['price_list_id' => $this->input['price_list_id'], 'currency_id' => $this->input['currency_id'],
                'language_id' => $this->input['language_id'], 'brand_ids' => [$this->input['brand_ids'][0], $extraBrand->id],
                'order_sheet_type_ids' => [$this->input['order_sheet_type_ids'][0], $extraSheet->id],
                'address_type_preview' => 'Szállítási,Számlázási', 'suggestion_notice' => null]);
        $this->assertDatabaseCount('partners', 0); // Opening the proposal never imports anything.
        $page->set('mountedActions.0.data.target_type', 'customer')
            ->set('mountedActions.0.data.price_list_id', $alternative->id)
            ->set('mountedActions.0.data.language_id', $language->id)
            ->set('mountedActions.0.data.brand_ids', [$extraBrand->id])
            ->set('mountedActions.0.data.order_sheet_type_ids', [$extraSheet->id])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $address = PartnerAddress::firstOrFail();
        $this->assertSame($alternative->id, $address->price_list_id);
        $this->assertSame($language->id, $address->language_id);
        $this->assertSame([$extraBrand->id], $address->brands()->pluck('brands.id')->all());
        $this->assertSame([$extraSheet->id], $address->orderSheetTypes()->pluck('order_sheet_types.id')->all());
        $this->assertFalse(Schema::hasColumn('partner_addresses', 'address_type'));
    }

    public function test_missing_or_inactive_suggestions_are_not_granted_and_have_a_visible_warning(): void
    {
        Brand::create(['code' => 'OFF', 'name' => 'Inaktív', 'active' => false]);
        $row = $this->row(['price_list_code' => 'MISSING', 'currency_code' => 'ZZZ', 'language_code' => 'NO',
            'brand_codes' => ['HT', 'OFF', 'UNKNOWN'], 'order_sheet_type_codes' => ['B', 'X']]);
        $defaults = app(PartnerPoolImporter::class)->defaults($row, 'customer');
        $this->assertNull($defaults['price_list_id']);
        $this->assertNull($defaults['currency_id']);
        $this->assertNull($defaults['language_id']);
        $this->assertSame($this->input['brand_ids'], $defaults['brand_ids']);
        $this->assertSame($this->input['order_sheet_type_ids'], $defaults['order_sheet_type_ids']);
        foreach (['Árlista: MISSING', 'Pénznem: ZZZ', 'Nyelv: NO', 'Márka: OFF', 'Márka: UNKNOWN', 'Rendelőlaptípus: X'] as $text) {
            $this->assertStringContainsString($text, $defaults['suggestion_notice']);
        }
        Livewire::test(ErpPartnerPool::class)->mountTableAction('importPartner', $row)
            ->assertTableActionDataSet(['suggestion_notice' => $defaults['suggestion_notice']]);
        $this->assertDatabaseCount('partners', 0);
    }

    public function test_absent_suggestions_leave_the_existing_manual_selection_flow_unchanged(): void
    {
        $row = $this->row();
        $defaults = app(PartnerPoolImporter::class)->defaults($row, 'customer');
        $this->assertSame([], $defaults['brand_ids']);
        $this->assertSame([], $defaults['order_sheet_type_ids']);
        $this->assertNull($defaults['price_list_id']);
        $this->assertNull($defaults['suggestion_notice']);
        $this->assertSame(['partner', 'address', 'partner_user'], $this->import($row)['created']);
    }

    public function test_order_type_suggestions_are_prefilled_editable_and_saved_only_for_the_new_address(): void
    {
        $retail = OrderType::where('code', 'VRBELO')->firstOrFail();
        $normal = OrderType::where('code', 'VRELO')->firstOrFail();
        $row = $this->row(['order_type_codes' => ['vrelo', 'VRBELO']]);
        $page = Livewire::test(ErpPartnerPool::class)->mountTableAction('importPartner', $row)
            ->assertTableActionDataSet(['order_type_ids' => [$normal->id, $retail->id]]);
        $this->assertDatabaseCount('partner_addresses', 0);
        $page->set('mountedActions.0.data.target_type', 'customer')
            ->set('mountedActions.0.data.price_list_id', $this->input['price_list_id'])
            ->set('mountedActions.0.data.currency_id', $this->input['currency_id'])
            ->set('mountedActions.0.data.language_id', $this->input['language_id'])
            ->set('mountedActions.0.data.brand_ids', $this->input['brand_ids'])
            ->set('mountedActions.0.data.order_sheet_type_ids', $this->input['order_sheet_type_ids'])
            ->set('mountedActions.0.data.order_type_ids', [$retail->id])->callMountedTableAction()->assertHasNoTableActionErrors();
        $address = PartnerAddress::firstOrFail();
        $this->assertSame([$retail->id], $address->orderTypes()->pluck('order_types.id')->all());
        $this->import($row, ['order_type_ids' => [$normal->id]]);
        $this->assertSame([$retail->id], $address->orderTypes()->pluck('order_types.id')->all());
        Livewire::test(EditPartnerAddress::class, ['record' => $address->id])->fillForm(['orderTypes' => [$normal->id, $retail->id]])
            ->call('save')->assertHasNoFormErrors();
        $this->assertEqualsCanonicalizing([$normal->id, $retail->id], $address->orderTypes()->pluck('order_types.id')->all());
    }

    public function test_unknown_inactive_or_missing_order_types_cannot_silently_grant_permissions(): void
    {
        OrderType::where('code', 'TSHARE')->update(['active' => false]);
        $row = $this->row(['order_type_codes' => ['VRELO', 'TSHARE', 'UNKNOWN']]);
        $defaults = app(PartnerPoolImporter::class)->defaults($row, 'customer');
        $this->assertSame($this->input['order_type_ids'], $defaults['order_type_ids']);
        $this->assertStringContainsString('Rendeléstípus: TSHARE', $defaults['suggestion_notice']);
        $this->assertStringContainsString('Rendeléstípus: UNKNOWN', $defaults['suggestion_notice']);
        foreach ([[99999], [OrderType::where('code', 'TSHARE')->value('id')]] as $ids) {
            try {
                $this->import($row, ['order_type_ids' => $ids]);
                $this->fail('Invalid order type permission was imported.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('partner_addresses', 0);
            }
        }
        $this->assertSame([], app(PartnerPoolImporter::class)->defaults($this->row(['addrid' => 'OTHER', 'order_type_codes' => null]), 'customer')['order_type_ids']);
        $result = $this->import($row, ['order_type_ids' => []]);
        $this->assertCount(0, PartnerAddress::findOrFail($result['address_id'])->orderTypes);
    }

    public function test_import_action_is_first_and_layout_preferences_survive_reentry_per_user(): void
    {
        $this->row(['address_type' => 'Szállítási', 'brand_codes' => ['HT'], 'order_sheet_type_codes' => ['B']]);
        $page = Livewire::test(ErpPartnerPool::class)->assertSuccessful()
            ->assertSee('data-pricing-resizable-columns', false)->assertSee('data-pricing-column-width-fit', false)
            ->assertSee('data-compact-column-manager', false);
        $table = $page->instance()->getTable();
        $this->assertSame(RecordActionsPosition::BeforeColumns, $table->getRecordActionsPosition());
        $this->assertTrue($table->hasReorderableColumns());
        $this->assertTrue($table->hasAction('exportExcel'));
        $columns = array_reverse($page->instance()->tableColumns);
        foreach ($columns as &$column) {
            if ($column['name'] === 'address_type') {
                $column['isToggled'] = false;
            }
        }
        unset($column);
        $widths = ['erp-partner-code' => 130, 'partner-name' => 220];
        $page->call('savePricingColumnWidths', $widths)->assertHasNoErrors();
        $this->assertArrayNotHasKey('html', $page->effects);
        $page->call('applyTableColumnManager', $columns, true)->assertHasNoErrors();
        session()->flush();
        $fresh = Livewire::test(ErpPartnerPool::class)->assertSet('pricingColumnWidths', $widths);
        $this->assertSame(array_column($columns, 'name'), array_column($fresh->instance()->tableColumns, 'name'));
        $this->assertTrue($fresh->instance()->isTableColumnToggledHidden('address_type'));
        $this->assertNotNull(AdminUiPreference::where('user_id', auth()->id())->where('preference_key', 'erp_partner_pool_column_widths')->first());
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        session()->flush();
        Livewire::test(ErpPartnerPool::class)->assertSet('pricingColumnWidths', []);
    }

    public function test_additive_migration_preserves_existing_snapshot_rows(): void
    {
        $row = $this->row();
        $migration = require database_path('migrations/2026_11_12_140000_add_suggestions_to_partnerpool.php');
        $migration->down();
        $this->assertDatabaseHas('partnerpool', ['id' => $row->id, 'partner_name' => 'ERP partner']);
        $migration->up();
        $this->assertDatabaseHas('partnerpool', ['id' => $row->id, 'partner_name' => 'ERP partner', 'brand_codes' => null, 'address_type' => null]);
        $this->assertSame($this->batch, PartnerPoolSyncState::find(1)->active_batch_id);
    }

    public function test_cancelling_import_preserves_saved_widths_and_creates_no_master_records(): void
    {
        $row = $this->row();
        $widths = ['erp-partner-code' => 110, 'partner-name' => 190];
        $page = Livewire::test(ErpPartnerPool::class)->call('savePricingColumnWidths', $widths);
        for ($cycle = 0; $cycle < 3; $cycle++) {
            $page->mountTableAction('importPartner', $row)->assertSet('pricingColumnWidths', $widths)
                ->unmountTableAction()->assertSet('pricingColumnWidths', $widths);
        }
        $this->assertSame($widths, AdminUiPreference::where('user_id', auth()->id())
            ->where('preference_key', 'erp_partner_pool_column_widths')->firstOrFail()->value);
        $this->assertDatabaseCount('partners', 0);
        $this->assertDatabaseCount('partner_addresses', 0);
        $this->assertDatabaseCount('partnerpool_import_logs', 0);
    }

    public function test_supplier_and_both_destinations_are_supported(): void
    {
        $row = $this->row();
        $result = $this->import($row, ['target_type' => 'both']);
        $this->assertSame(['partner', 'address', 'partner_user', 'supplier'], $result['created']);
        $this->assertDatabaseHas('suppliers', ['erp_partner_code' => 'P000001', 'addrid' => '000123', 'country_code' => 'HU']);
        $supplierOnly = $this->row(['erp_partner_code' => 'S000002', 'addrid' => null, 'address_name' => null, 'partner_type' => 'supplier']);
        $this->import($supplierOnly, ['target_type' => 'supplier', 'country' => 'CN']);
        $this->assertDatabaseCount('partners', 1);
        $this->assertDatabaseCount('partner_users', 1);
        $this->assertDatabaseHas('suppliers', ['erp_partner_code' => 'S000002', 'country_code' => 'CN']);
    }

    public function test_existing_master_data_and_address_permissions_are_never_overwritten(): void
    {
        $row = $this->row();
        $this->import($row, ['target_type' => 'both']);
        $partner = Partner::first();
        $partner->update(['name' => 'Kézzel javított']);
        $address = PartnerAddress::first();
        $address->update(['street' => 'Helyi cím', 'active' => false]);
        $address->brands()->detach();
        $supplier = Supplier::first();
        $supplier->update(['name' => 'Helyi beszállító']);
        $result = $this->import($row, ['target_type' => 'both']);
        $this->assertSame([], $result['created']);
        $this->assertSame('Kézzel javított', $partner->fresh()->name);
        $this->assertSame('Helyi cím', $address->fresh()->street);
        $this->assertFalse($address->fresh()->active);
        $this->assertDatabaseCount('partner_address_brand', 0);
        $this->assertSame('Helyi beszállító', $supplier->fresh()->name);
        $this->assertDatabaseCount('partners', 1);
        $this->assertDatabaseCount('partner_addresses', 1);
        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_existing_user_including_inactive_address_user_is_preserved_and_not_duplicated(): void
    {
        $row = $this->row();
        $result = $this->import($row);
        $user = PartnerUser::findOrFail($result['partner_user_id']);
        $user->update(['name' => 'Manual contact', 'email' => 'manual@example.invalid',
            'password' => 'unchanged-password', 'role' => PartnerUser::ROLE_ADDRESS_USER, 'active' => false]);
        $user->addresses()->attach($result['address_id']);
        $before = $user->fresh()->getAttributes();
        $row->update(['partner_email' => null, 'contact_name' => null]);
        $this->assertSame([], $this->import($row)['created']);
        $secondAddress = $this->row(['addrid' => '000124', 'partner_email' => 'different@example.invalid', 'contact_name' => 'Other name']);
        $this->assertSame(['address'], $this->import($secondAddress)['created']);
        $this->assertDatabaseCount('partner_users', 1);
        $this->assertSame($before, $user->fresh()->getAttributes());
        $this->assertSame([$result['address_id']], $user->addresses()->pluck('partner_addresses.id')->all());
        $this->assertTrue(Hash::check('unchanged-password', $user->fresh()->password));
    }

    public function test_import_creates_missing_account_for_existing_partner_and_normalizes_source_identity(): void
    {
        $partner = Partner::create(['erp_partner_code' => 'P000001', 'name' => 'Existing partner', 'email' => 'kept@example.invalid']);
        $row = $this->row(['partner_email' => '  Partner@Example.Invalid ', 'contact_name' => ' Contact Person ']);
        $result = $this->import($row);
        $this->assertSame(['address', 'partner_user'], $result['created']);
        $this->assertSame($partner->id, $result['partner_id']);
        $this->assertDatabaseHas('partner_users', ['partner_id' => $partner->id, 'name' => 'Contact Person', 'email' => 'partner@example.invalid']);
        $this->assertSame('kept@example.invalid', $partner->fresh()->email);
        $this->assertSame([], $this->import($row)['created']);
    }

    public function test_assigned_sales_representative_does_not_replace_a_customers_own_account(): void
    {
        $partner = Partner::create(['erp_partner_code' => 'P000001', 'name' => 'Customer']);
        $repPartner = Partner::create(['erp_partner_code' => 'P000444', 'name' => 'Representative']);
        $rep = PartnerUser::create(['partner_id' => $repPartner->id, 'name' => 'Rep', 'email' => 'rep@example.invalid',
            'password' => 'keep', 'role' => PartnerUser::ROLE_SALES_REP, 'active' => true]);
        $rep->partners()->attach($partner);
        $result = $this->import($this->row());
        $this->assertContains('partner_user', $result['created']);
        $this->assertDatabaseCount('partner_users', 2);
        $this->assertSame([$partner->id], $rep->partners()->pluck('partners.id')->all());
    }

    public function test_invalid_or_missing_account_details_roll_back_the_import(): void
    {
        foreach ([['partner_email' => null], ['partner_email' => 'not-an-email'], ['partner_email' => 'first@example.invalid;second@example.invalid'],
            ['contact_name' => '  '], ['contact_name' => str_repeat('N', 256)]] as $bad) {
            try {
                $this->import($this->row($bad));
                $this->fail('Invalid account details were accepted');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey(array_key_exists('contact_name', $bad) ? 'new_user_name' : 'new_user_email', $error->errors());
            }
        }
        $this->assertDatabaseCount('partners', 0);
        $this->assertDatabaseCount('partner_addresses', 0);
        $this->assertDatabaseCount('partner_users', 0);
        $this->assertDatabaseCount('partnerpool_import_logs', 0);
    }

    public function test_duplicate_email_never_reassigns_another_partners_account(): void
    {
        $other = Partner::create(['erp_partner_code' => 'OTHER', 'name' => 'Other partner']);
        $account = PartnerUser::create(['partner_id' => $other->id, 'name' => 'Other user', 'email' => 'PARTNER@EXAMPLE.INVALID',
            'password' => 'keep-password', 'role' => PartnerUser::ROLE_PARTNER_ADMIN, 'active' => true]);
        $before = $account->fresh()->getAttributes();
        try {
            $this->import($this->row());
            $this->fail('Duplicate email was accepted');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('new_user_email', $error->errors());
        }
        $this->assertSame($before, $account->fresh()->getAttributes());
        $this->assertDatabaseCount('partners', 1);
        $this->assertDatabaseCount('partner_addresses', 0);
        $this->assertDatabaseCount('partner_users', 1);
        $this->assertDatabaseCount('partnerpool_import_logs', 0);
    }

    public function test_invalid_manual_account_values_do_not_fall_back_to_pool_defaults(): void
    {
        $row = $this->row();
        foreach (['new_user_email', 'new_user_name'] as $field) {
            foreach ([null, ['unexpected']] as $value) {
                try {
                    $this->import($row, [$field => $value]);
                    $this->fail('Invalid manual account value was accepted');
                } catch (ValidationException $error) {
                    $this->assertArrayHasKey($field, $error->errors());
                }
            }
        }
        $this->assertDatabaseCount('partners', 0);
        $this->assertDatabaseCount('partner_addresses', 0);
        $this->assertDatabaseCount('partner_users', 0);
        $this->assertDatabaseCount('partnerpool_import_logs', 0);
    }

    public function test_account_creation_requires_its_native_permission_and_existing_account_needs_no_reset_permission(): void
    {
        $row = $this->row();
        $operator = User::factory()->create();
        foreach (['View:ErpPartnerPool', 'Import:PartnerPool', 'Create:Partner', 'Create:PartnerAddress'] as $name) {
            $operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($operator);
        try {
            $this->import($row);
            $this->fail('Account creation permission was bypassed');
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('partners', 0);
        $this->assertDatabaseCount('partner_users', 0);
        $operator->givePermissionTo(Permission::findOrCreate('Create:PartnerUser', 'web'));
        $this->import($row);
        $operator->revokePermissionTo('Create:PartnerUser');
        $this->assertSame([], $this->import($row)['created']);
    }

    public function test_account_fields_are_prefilled_and_can_be_repaired_without_changing_the_pool(): void
    {
        $row = $this->row(['partner_email' => 'bad', 'contact_name' => null]);
        $page = Livewire::test(ErpPartnerPool::class)->mountTableAction('importPartner', $row)
            ->assertTableActionDataSet(['new_user_email' => 'bad', 'new_user_name' => '', 'attach_existing_user' => false]);
        $page->setTableActionData(['source_batch_id' => $this->batch] + $this->input)
            ->callMountedTableAction()->assertHasTableActionErrors(['new_user_email', 'new_user_name']);
        $this->assertDatabaseCount('partners', 0);
        $page->setTableActionData(['new_user_email' => 'fixed@example.invalid', 'new_user_name' => 'Fixed Contact'])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertDatabaseHas('partner_users', ['email' => 'fixed@example.invalid', 'name' => 'Fixed Contact']);
        $this->assertSame('bad', $row->fresh()->partner_email);
        $this->assertNull($row->fresh()->contact_name);
        $this->assertSame('bad', Partner::firstOrFail()->email, 'Repair applies to the new account only');
    }

    public function test_existing_email_requires_opt_in_then_only_the_selected_address_is_granted_for_each_role(): void
    {
        foreach ([PartnerUser::ROLE_PARTNER_ADMIN, PartnerUser::ROLE_ADDRESS_USER, PartnerUser::ROLE_SALES_REP] as $i => $role) {
            $owner = Partner::create(['erp_partner_code' => 'OWNER'.$i, 'name' => 'Original partner']);
            $ownAddress = PartnerAddress::create(['partner_id' => $owner->id, 'addrid' => 'OWN'.$i, 'name' => 'Original address']);
            $account = PartnerUser::create(['partner_id' => $owner->id, 'role' => $role, 'name' => 'Existing Person',
                'email' => 'link'.$i.'@example.invalid', 'password' => 'keep-password', 'active' => true]);
            $account->addresses()->attach($ownAddress);
            $before = $account->fresh()->getAttributes();
            $row = $this->row(['erp_partner_code' => 'LINK'.$i, 'addrid' => 'LINK-ADDRESS'.$i, 'partner_email' => $account->email]);
            try {
                $this->import($row);
                $this->fail('Existing email was linked without consent');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('new_user_email', $error->errors());
            }
            $this->assertDatabaseMissing('partners', ['erp_partner_code' => 'LINK'.$i]);
            $result = $this->import($row, ['attach_existing_user' => true, 'new_user_name' => 'Ignored Name']);
            $this->assertFalse($result['partner_user_created']);
            $this->assertTrue($result['partner_user_linked']);
            $this->assertContains('partner_user_address:'.$account->id, $result['created']);
            $this->assertSame($before, $account->fresh()->getAttributes());
            $this->assertTrue(Hash::check('keep-password', $account->fresh()->password));
            $selected = PartnerAddress::findOrFail($result['address_id']);
            $other = PartnerAddress::create(['partner_id' => $result['partner_id'], 'addrid' => 'UNSELECTED'.$i, 'name' => 'Other address']);
            $this->assertTrue($account->fresh()->canAccessAddress($selected));
            $this->assertTrue($account->fresh()->canAccessPartner($selected->partner));
            $this->assertTrue($account->fresh()->canAccessAddress($ownAddress));
            $this->assertFalse($account->fresh()->canAccessAddress($other));
            $this->assertSame([], $this->import($row)['created'], 'Repeating an already-linked address must be idempotent');
            $this->assertSame(1, $account->addresses()->count());
            $this->assertSame(1, $account->additionalAddresses()->count());
        }
    }

    public function test_duplicate_email_can_be_confirmed_and_linked_in_the_same_import_modal_after_error(): void
    {
        $owner = Partner::create(['erp_partner_code' => 'OWNER', 'name' => 'Original']);
        $account = PartnerUser::create(['partner_id' => $owner->id, 'role' => PartnerUser::ROLE_PARTNER_ADMIN,
            'name' => 'Existing user', 'email' => 'partner@example.invalid', 'password' => 'keep', 'active' => true]);
        $row = $this->row();
        $page = Livewire::test(ErpPartnerPool::class)->mountTableAction('importPartner', $row)
            ->assertTableActionDataSet(['attach_existing_user' => false])
            ->setTableActionData(['source_batch_id' => $this->batch] + $this->input)
            ->callMountedTableAction()->assertHasTableActionErrors(['new_user_email']);
        $this->assertDatabaseCount('partners', 1);
        $page->setTableActionData(['attach_existing_user' => true])->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertDatabaseCount('partner_users', 1);
        $this->assertSame([$row->addrid], $account->additionalAddresses()->pluck('addrid')->all());
        $this->assertTrue(Hash::check('keep', $account->fresh()->password));
    }

    public function test_pool_grant_does_not_activate_a_partner_admins_old_ignored_foreign_address_assignment(): void
    {
        $owner = Partner::create(['erp_partner_code' => 'OWNER', 'name' => 'Original']);
        $oldForeignPartner = Partner::create(['erp_partner_code' => 'OLD-FOREIGN', 'name' => 'Unrelated']);
        $oldAddress = PartnerAddress::create(['partner_id' => $oldForeignPartner->id, 'addrid' => 'OLD-A', 'name' => 'Old assignment']);
        $account = PartnerUser::create(['partner_id' => $owner->id, 'role' => PartnerUser::ROLE_PARTNER_ADMIN,
            'name' => 'Existing user', 'email' => 'partner@example.invalid', 'password' => 'keep', 'active' => true]);
        $account->addresses()->attach($oldAddress);
        $this->assertFalse($account->canAccessAddress($oldAddress));
        $result = $this->import($this->row(), ['attach_existing_user' => true]);
        $this->assertTrue($account->fresh()->canAccessAddress(PartnerAddress::findOrFail($result['address_id'])));
        $this->assertFalse($account->fresh()->canAccessAddress($oldAddress));
        $this->assertFalse($account->fresh()->canAccessPartner($oldForeignPartner));
        $this->assertSame([$oldAddress->id], $account->addresses()->pluck('partner_addresses.id')->all());
    }

    public function test_linking_requires_update_account_permission_and_never_activates_a_disabled_account(): void
    {
        $owner = Partner::create(['erp_partner_code' => 'OWNER', 'name' => 'Original']);
        $account = PartnerUser::create(['partner_id' => $owner->id, 'role' => PartnerUser::ROLE_PARTNER_ADMIN,
            'name' => 'Disabled user', 'email' => 'partner@example.invalid', 'password' => 'keep', 'active' => false]);
        $operator = User::factory()->create();
        foreach (['View:ErpPartnerPool', 'Import:PartnerPool', 'Create:Partner', 'Create:PartnerAddress', 'Create:PartnerUser'] as $name) {
            $operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($operator);
        $row = $this->row();
        try {
            $this->import($row, ['attach_existing_user' => true]);
            $this->fail('Update permission was bypassed');
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('partner_addresses', 0);
        $this->assertDatabaseCount('partner_user_address_grants', 0);
        $operator->givePermissionTo(Permission::findOrCreate('Update:PartnerUser', 'web'));
        $this->import($row, ['attach_existing_user' => true]);
        $this->assertFalse($account->fresh()->active);
        $this->assertDatabaseCount('partner_users', 1);
        $this->assertDatabaseCount('partner_user_address_grants', 1);
    }

    public function test_partner_admins_additional_address_link_is_visible_and_can_be_revoked_without_changing_owner(): void
    {
        $owner = Partner::create(['erp_partner_code' => 'OWNER', 'name' => 'Original']);
        $account = PartnerUser::create(['partner_id' => $owner->id, 'role' => PartnerUser::ROLE_PARTNER_ADMIN,
            'name' => 'Existing user', 'email' => 'partner@example.invalid', 'password' => 'keep', 'active' => true]);
        $result = $this->import($this->row(), ['attach_existing_user' => true]);
        $page = Livewire::test(EditPartnerUser::class, ['record' => $account->id])->assertSuccessful()
            ->assertFormSet(['additionalAddresses' => [$result['address_id']]]);
        $page->fillForm(['additionalAddresses' => []])->call('save')->assertHasNoFormErrors();
        $this->assertSame($owner->id, $account->fresh()->partner_id);
        $this->assertFalse($account->fresh()->canAccessAddress(PartnerAddress::findOrFail($result['address_id'])));
        $this->assertDatabaseCount('partner_users', 1);
    }

    public function test_an_address_owned_by_another_partner_is_not_moved_or_duplicated(): void
    {
        $row = $this->row();
        $other = Partner::create(['erp_partner_code' => 'OTHER', 'name' => 'Másik partner']);
        $old = PartnerAddress::create(['partner_id' => $other->id, 'addrid' => $row->addrid, 'name' => 'Régi cím']);
        try {
            $this->import($row);
            $this->fail('Conflicting address accepted');
        } catch (ValidationException) {
        }
        $this->assertSame($other->id, $old->fresh()->partner_id);
        $this->assertDatabaseCount('partners', 1);
        $this->assertDatabaseCount('partner_addresses', 1);
        $this->assertDatabaseCount('partnerpool_import_logs', 0);
    }

    public function test_stale_snapshots_and_inactive_or_incompatible_types_are_rejected(): void
    {
        $row = $this->row();
        try {
            app(PartnerPoolImporter::class)->import($row->id, (string) Str::uuid(), $this->input);
            $this->fail();
        } catch (ValidationException) {
        }
        foreach ([['partner_active' => false], ['partner_active' => true, 'address_active' => false],
            ['address_active' => true, 'partner_type' => 'supplier']] as $change) {
            $row->update($change);
            try {
                $this->import($row);
                $this->fail();
            } catch (ValidationException) {
            }
        }
        $this->assertDatabaseCount('partners', 0);
    }

    public function test_currency_country_and_address_permissions_are_validated_before_creation(): void
    {
        $row = $this->row(['country' => '36']);
        $foreign = Currency::create(['code' => 'EUR', 'name' => 'Euro', 'active' => true]);
        foreach ([['country' => '36'], ['currency_id' => $foreign->id], ['brand_ids' => []], ['order_sheet_type_ids' => [9999]]] as $bad) {
            try {
                $this->import($row, $bad);
                $this->fail();
            } catch (ValidationException) {
            }
        }
        $this->assertNull(app(PartnerPoolImporter::class)->defaults($row, 'customer')['country']);
        $this->assertDatabaseCount('partners', 0);
    }

    public function test_native_create_permissions_are_required_and_failures_roll_back_all_targets(): void
    {
        $row = $this->row();
        $user = User::factory()->create();
        $role = Role::findOrCreate('Pool operator', 'web');
        foreach (['View:ErpPartnerPool', 'Import:PartnerPool', 'Create:Partner'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $user->assignRole($role);
        $this->actingAs($user);
        try {
            $this->import($row);
            $this->fail();
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('partners', 0);
        $role->givePermissionTo(Permission::findOrCreate('Create:PartnerAddress', 'web'));
        try {
            $this->import($row, ['target_type' => 'both']);
            $this->fail();
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('partners', 0);
        $this->assertDatabaseCount('partner_addresses', 0);
        $this->assertDatabaseCount('partnerpool_import_logs', 0);
    }

    public function test_page_only_lists_the_active_snapshot_and_opens_the_import_modal(): void
    {
        $row = $this->row();
        $old = $this->row(['batch_id' => (string) Str::uuid(), 'erp_partner_code' => 'OLD']);
        $page = Livewire::test(ErpPartnerPool::class)->assertSuccessful()->assertCanSeeTableRecords([$row])->assertCanNotSeeTableRecords([$old])
            ->mountTableAction('importPartner', $row)->assertTableActionDataSet(['source_batch_id' => $this->batch, 'target_type' => 'both']);
        $page->setTableActionData(['source_batch_id' => $this->batch] + $this->input)->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertDatabaseCount('partners', 1);
        $this->assertDatabaseCount('partner_addresses', 1);
    }

    public function test_users_without_pool_permissions_cannot_import(): void
    {
        $row = $this->row();
        $this->actingAs(User::factory()->create());
        $this->assertFalse(ErpPartnerPool::canAccess());
        try {
            $this->import($row);
            $this->fail();
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('partners', 0);
    }

    public function test_snapshot_replacement_does_not_update_imported_masters(): void
    {
        $row = $this->row();
        $this->import($row);
        $oldName = Partner::first()->name;
        $newBatch = (string) Str::uuid();
        $this->row(['batch_id' => $newBatch, 'partner_name' => 'ERP megváltozott']);
        PartnerPoolSyncState::findOrFail(1)->update(['active_batch_id' => $newBatch]);
        PartnerPool::where('batch_id', $this->batch)->delete();
        $this->assertSame($oldName, Partner::first()->name);
        $this->assertDatabaseCount('partnerpool_import_logs', 1);
        $this->assertSame($newBatch, PartnerPool::currentSnapshot()->first()->batch_id);
    }

    public function test_supplier_only_operator_gets_only_the_supplier_target_and_no_customer_records(): void
    {
        $row = $this->row(['street' => str_repeat('A', 300)]);
        $user = User::factory()->create();
        foreach (['View:ErpPartnerPool', 'Import:PartnerPool', 'Create:Supplier'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        Livewire::test(ErpPartnerPool::class)->mountTableAction('importPartner', $row)
            ->assertTableActionDataSet(['target_type' => 'supplier'])
            ->setTableActionData(['source_batch_id' => $this->batch, 'target_type' => 'supplier', 'country' => 'HU'])
            ->callMountedTableAction()->assertHasNoTableActionErrors();

        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseCount('partners', 0);
        $this->assertDatabaseCount('partner_addresses', 0);
    }
}

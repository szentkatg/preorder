<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Models\Brand;
use App\Models\Color;
use App\Models\ItemMainGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSheetType;
use App\Models\OrderStatusLog;
use App\Models\OrderType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\Product;
use App\Models\Season;
use App\Models\Sku;
use App\Models\User;
use App\Services\Orders\OrderReferenceNumbers;
use Filament\Facades\Filament;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderReferenceNumbersTest extends TestCase
{
    use RefreshDatabase;

    private Partner $partner;

    private array $attributes;

    private OrderReferenceNumbers $numbers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8))]);
        $this->numbers = app(OrderReferenceNumbers::class);
        $this->partner = Partner::create(['erp_partner_code' => 'P000035', 'name' => 'Partner', 'active' => true]);
        $season = Season::create(['code' => 'W27', 'name' => 'Winter']);
        $brand = Brand::create(['code' => 'HT', 'name' => 'Heavy Tools']);
        $type = OrderSheetType::create(['code' => 'T', 'name' => 'Textile']);
        $address = PartnerAddress::create(['partner_id' => $this->partner->id, 'addrid' => '36', 'name' => 'Address', 'active' => true]);
        $address->brands()->attach($brand);
        $address->orderSheetTypes()->attach($type);
        $this->attributes = ['partner_id' => $this->partner->id, 'partner_address_id' => $address->id,
            'season_id' => $season->id, 'brand_id' => $brand->id, 'order_sheet_type_id' => $type->id,
            'order_type_id' => OrderType::where('code', 'VRELO')->value('id'), 'status' => 'draft'];
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_14_100000_limit_order_references_and_assign_partner_numbers.php');
    }

    public function test_preview_does_not_reserve_and_stale_previews_receive_distinct_numbers(): void
    {
        $firstPreview = $this->numbers->suggest($this->partner);
        $this->assertSame('PRP000035001', $firstPreview);
        $this->assertSame($firstPreview, $this->numbers->suggest($this->partner));
        $this->assertDatabaseCount('order_reference_counters', 0);
        $first = $this->numbers->create($this->attributes + ['reference_number' => $firstPreview], true);
        $second = $this->numbers->create($this->attributes + ['reference_number' => $firstPreview], true);
        $this->assertSame('PRP000035001', $first->reference_number);
        $this->assertSame('PRP000035002', $second->reference_number);
        $this->assertSame(12, strlen($second->reference_number));
        $second->delete();
        $this->assertSame('PRP000035003', $this->numbers->suggest($this->partner));
    }

    public function test_truncated_partner_codes_and_other_seasons_share_the_same_number_sequence(): void
    {
        $this->numbers->create($this->attributes, true);
        $second = Partner::create(['erp_partner_code' => 'P000035X', 'name' => 'Other partner']);
        $address = PartnerAddress::create(['partner_id' => $second->id, 'addrid' => '37', 'name' => 'Other address']);
        $summer = Season::create(['code' => 'S27', 'name' => 'Summer']);
        $this->assertSame('PRP000035002', $this->numbers->suggest($second));
        $created = $this->numbers->create(array_replace($this->attributes,
            ['partner_id' => $second->id, 'partner_address_id' => $address->id, 'season_id' => $summer->id]), true);
        $this->assertSame('PRP000035002', $created->reference_number);
        $this->assertSame('PRP000035003', $this->numbers->suggest($this->partner));
    }

    public function test_manual_reference_is_preserved_and_existing_pr_references_reserve_their_numbers(): void
    {
        $custom = $this->numbers->create($this->attributes + ['reference_number' => ' CUSTOM-01 ']);
        $this->assertSame('CUSTOM-01', $custom->reference_number);
        $this->numbers->create($this->attributes + ['reference_number' => 'PRP000035021']);
        Order::create($this->attributes + ['reference_number' => 'PRP000035030']);
        $this->assertSame('PRP000035031', $this->numbers->suggest($this->partner));
        $this->expectException(ValidationException::class);
        $this->numbers->create($this->attributes + ['reference_number' => 'prp000035021']);
    }

    public function test_exhausted_sequence_never_wraps_or_creates_an_order(): void
    {
        $this->numbers->create($this->attributes + ['reference_number' => 'PRP000035999']);
        try {
            $this->numbers->create($this->attributes, true);
            $this->fail('The three-digit serial must not wrap.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reference_number', $error->errors());
        }
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('order_reference_counters', ['prefix' => 'P000035', 'last_number' => 999]);
    }

    public function test_manual_pr_zero_serial_is_rejected_without_reserving_a_counter(): void
    {
        try {
            $this->numbers->create($this->attributes + ['reference_number' => 'PRP000035000']);
            $this->fail('Zero is not a valid serial.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reference_number', $error->errors());
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_reference_counters', 0);
    }

    public function test_overlong_manual_reference_is_rejected_without_saving(): void
    {
        $this->expectException(ValidationException::class);
        $this->numbers->create($this->attributes + ['reference_number' => 'THIRTEEN-1234']);
    }

    public function test_conversion_changes_only_references_and_keeps_a_reversible_mapping(): void
    {
        $this->migration()->down();
        $old = Order::create($this->attributes + ['reference_number' => 'LEGACY-1', 'sordid' => 331332]);
        $old->update(['status' => 'loaded']);
        $group = ItemMainGroup::create(['code' => 'T01', 'name' => 'Group']);
        $product = Product::create(['model_code' => 'MODEL', 'name_hu' => 'Product',
            'season_id' => $old->season_id, 'item_main_group_id' => $group->id,
            'brand_id' => $old->brand_id, 'order_sheet_type_id' => $old->order_sheet_type_id]);
        $color = Color::create(['product_id' => $product->id, 'code' => '01', 'name_hu' => 'BLACK']);
        $sku = Sku::create(['product_id' => $product->id, 'color_id' => $color->id, 'sku_code' => 'MODEL01', 'sku_name' => 'Product']);
        $item = OrderItem::create(['order_id' => $old->id, 'sku_id' => $sku->id,
            'quantity' => 150, 'unit_price' => 12, 'line_total' => 1800]);
        $itemBefore = $item->fresh()->getAttributes();
        $log = OrderStatusLog::create(['order_id' => $old->id, 'reference_number' => 'LEGACY-1',
            'partner_user_id' => 123, 'user_name' => 'Representative', 'user_email' => 'rep@example.test',
            'event' => 'erp_loaded', 'source' => 'erp_api', 'from_status' => 'submitted', 'to_status' => 'loaded',
            'occurred_at' => now(), 'email_requested' => false, 'email_status' => 'not_requested']);
        $long = Order::create($this->attributes + ['reference_number' => 'CUSTOM-2']);
        // Simulate the old VARCHAR(100) data without the new model validator.
        DB::table('orders')->where('id', $long->id)->update(['reference_number' => 'W27 Premium Brand Csíkszereda']);
        $custom = Order::create($this->attributes + ['reference_number' => 'CUSTOM-OK']);
        $existing = Order::create($this->attributes + ['reference_number' => 'PRP000035005']);
        $before = $old->fresh()->getAttributes();
        $plan = $this->numbers->conversionPlan();
        $this->assertCount(2, $plan['changes']);
        $this->assertFalse(Schema::hasTable('order_reference_counters'));
        $this->artisan('orders:reference-plan')->expectsOutputToContain('LEGACY-1')->assertSuccessful();
        $this->migration()->up();
        $this->assertSame('PRP000035006', $old->fresh()->reference_number);
        $this->assertSame('PRP000035007', $long->fresh()->reference_number);
        $this->assertSame('CUSTOM-OK', $custom->fresh()->reference_number);
        $this->assertSame('PRP000035005', $existing->fresh()->reference_number);
        unset($before['reference_number']);
        $after = $old->fresh()->getAttributes();
        unset($after['reference_number']);
        $this->assertSame($before, $after);
        $this->assertSame($itemBefore, $item->fresh()->getAttributes());
        $this->assertSame('LEGACY-1', $log->fresh()->reference_number);
        $this->assertDatabaseHas('order_reference_changes', ['order_id' => $old->id,
            'old_reference' => 'LEGACY-1', 'new_reference' => 'PRP000035006']);
        $this->assertSame('varchar', Schema::getColumnType('orders', 'reference_number'));
        $this->assertTrue(Schema::hasIndex('orders', 'orders_reference_context_unique'));
        $this->assertSame('PRP000035008', $this->numbers->suggest($this->partner));
        $this->migration()->up();
        $this->assertDatabaseCount('order_reference_changes', 2);
        $this->artisan('orders:reference-plan', ['--applied' => true, '--json' => true])
            ->expectsOutputToContain('LEGACY-1')->assertSuccessful();
        $this->migration()->down();
        $this->assertSame('LEGACY-1', $old->fresh()->reference_number);
        $this->assertSame('W27 Premium Brand Csíkszereda', $long->fresh()->reference_number);
        $this->assertSame($itemBefore, $item->fresh()->getAttributes());
    }

    public function test_conversion_capacity_is_checked_before_creating_tables_or_changing_data(): void
    {
        $this->migration()->down();
        Order::create($this->attributes + ['reference_number' => 'PRP000035999']);
        Order::create($this->attributes + ['reference_number' => 'LEGACY-2']);
        try {
            $this->migration()->up();
            $this->fail('Migration must fail before changing any data.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reference_number', $error->errors());
        }
        $this->assertFalse(Schema::hasTable('order_reference_counters'));
        $this->assertFalse(Schema::hasTable('order_reference_changes'));
        $this->assertDatabaseHas('orders', ['reference_number' => 'LEGACY-2']);
    }

    public function test_mysql_reference_column_change_compiles_to_varchar_twelve(): void
    {
        // SQLite omits VARCHAR lengths; verify the SQL of the deployed engine as well.
        $connection = new MySqlConnection(null);
        $connection->useDefaultSchemaGrammar();
        $blueprint = new Blueprint($connection, 'orders');
        $blueprint->string('reference_number', OrderReferenceNumbers::MAX_LENGTH)->nullable()->change();
        $this->assertSame(['alter table `orders` modify `reference_number` varchar(12) null'], $blueprint->toSql());
    }

    public function test_rollback_refuses_to_overwrite_a_subsequently_edited_reference(): void
    {
        $this->migration()->down();
        $order = Order::create($this->attributes + ['reference_number' => 'LEGACY-3']);
        $this->migration()->up();
        $order->refresh()->update(['reference_number' => 'EDITED']);
        try {
            $this->migration()->down();
            $this->fail('Rollback must not erase a later edit.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('review before rollback', $error->getMessage());
        }
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'reference_number' => 'EDITED']);
        $this->assertDatabaseCount('order_reference_changes', 1);
    }

    public function test_admin_partner_selection_offers_a_reference_and_creation_reallocates_a_stale_offer(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin, 'web');
        $page = Livewire::test(CreateOrder::class)->fillForm(['partner_id' => $this->partner->id]);
        $page->assertSet('data.reference_number', 'PRP000035001');
        $page->fillForm($this->attributes + ['reference_number' => 'PRP000035001']);
        $this->numbers->create($this->attributes, true);
        $page->call('create')->assertHasNoErrors();
        $this->assertDatabaseHas('orders', ['reference_number' => 'PRP000035002']);
    }

    public function test_admin_custom_reference_is_editable_but_limited_to_twelve_characters(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin, 'web');
        $page = Livewire::test(CreateOrder::class)->fillForm($this->attributes + ['reference_number' => 'OVERLONG-1234']);
        $page->call('create')->assertHasErrors(['data.reference_number' => 'max']);
        $page->fillForm(['reference_number' => 'MY-OWN'])->call('create')->assertHasNoErrors();
        $this->assertDatabaseHas('orders', ['reference_number' => 'MY-OWN']);
    }
}

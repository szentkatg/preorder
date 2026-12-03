<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Brand;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ItemAssortment;
use App\Models\ItemMainGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSheetType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Season;
use App\Models\Sku;
use App\Models\User;
use App\Services\CatalogDeletionService;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CatalogDeletionProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private Color $color;

    private Sku $sku;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        app()->setLocale('hu');
        $season = Season::create(['code' => 'W27', 'name' => 'Winter']);
        $group = ItemMainGroup::create(['code' => 'B01', 'name' => 'Bags']);
        $brand = Brand::create(['code' => 'HT', 'name' => 'Heavy Tools']);
        $sheet = OrderSheetType::create(['code' => 'B', 'name' => 'Bags']);
        $this->product = Product::create(['season_id' => $season->id, 'item_main_group_id' => $group->id,
            'brand_id' => $brand->id, 'order_sheet_type_id' => $sheet->id, 'model_code' => 'A19001W27',
            'name_hu' => 'AUSTIN', 'active' => true, 'visible_to_partners' => false]);
        $this->color = Color::create(['product_id' => $this->product->id, 'code' => '01', 'name_hu' => 'NEON']);
        $this->sku = Sku::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'sku_code' => 'A19001W2701.ONE SIZE', 'sku_name' => 'AUSTIN NEON', 'type' => 'normal']);
    }

    private function addOrder(?Sku $sku = null): void
    {
        $partner = Partner::create(['erp_partner_code' => 'P01', 'name' => 'Partner']);
        $address = PartnerAddress::create(['partner_id' => $partner->id, 'addrid' => '1', 'name' => 'Shop']);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint']);
        $list = PriceList::create(['code' => 'WHOLE', 'name' => 'Wholesale', 'type' => 'wholesale', 'currency_id' => $currency->id]);
        $order = Order::create(['season_id' => $this->product->season_id, 'partner_id' => $partner->id,
            'partner_address_id' => $address->id, 'brand_id' => $this->product->brand_id,
            'order_sheet_type_id' => $this->product->order_sheet_type_id, 'reference_number' => 'TEST',
            'currency_id' => $currency->id, 'price_list_id' => $list->id, 'status' => 'submitted']);
        OrderItem::create(['order_id' => $order->id, 'sku_id' => ($sku ?? $this->sku)->id,
            'quantity' => 101, 'unit_price' => 100, 'line_total' => 10100]);
    }

    public static function entities(): array
    {
        return [['product'], ['color'], ['sku']];
    }

    #[DataProvider('entities')]
    public function test_ordered_entities_cannot_be_deleted_even_when_hidden(string $entity): void
    {
        $this->addOrder();
        try {
            $this->{$entity}->delete();
            $this->fail('Ordered master data must not be deleted.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('rendelés', $exception->getMessage());
        }
        $this->assertSame(101, OrderItem::sum('quantity'));
        $this->assertNotNull($this->{$entity}->fresh());
    }

    #[DataProvider('entities')]
    public function test_visibility_flag_alone_protects_models_colors_and_skus(string $entity): void
    {
        $this->product->update(['visible_to_partners' => true, 'active' => false]);
        $this->color->update(['active' => false]);
        $this->sku->update(['active' => false]);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('láthatósága');
        $this->{$entity}->delete();
    }

    #[DataProvider('entities')]
    public function test_unordered_hidden_entities_can_be_deleted(string $entity): void
    {
        $this->assertSame(1, app(CatalogDeletionService::class)->delete([$this->{$entity}]));
        $this->assertNull($this->{$entity}->fresh());
    }

    #[DataProvider('entities')]
    public function test_raw_deletion_is_blocked_by_database_for_visible_entities(string $entity): void
    {
        $this->product->update(['visible_to_partners' => true]);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('CATALOG_DELETE_BLOCKED');
        DB::table($this->{$entity}->getTable())->where('id', $this->{$entity}->id)->delete();
    }

    #[DataProvider('entities')]
    public function test_raw_deletion_is_blocked_by_database_for_ordered_entities(string $entity): void
    {
        $this->addOrder();
        try {
            DB::table($this->{$entity}->getTable())->where('id', $this->{$entity}->id)->delete();
            $this->fail('Raw deletion must not erase orders.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('CATALOG_DELETE_BLOCKED', $exception->getMessage());
        }
        $this->assertSame(101, OrderItem::sum('quantity'));
    }

    public function test_order_item_fk_is_restrict_not_cascade(): void
    {
        $foreignKeys = DB::select('PRAGMA foreign_key_list(order_items)');
        $skuKey = collect($foreignKeys)->firstWhere('from', 'sku_id');
        $this->assertSame('RESTRICT', $skuKey->on_delete);
        $this->addOrder();
        DB::unprepared('DROP TRIGGER catalog_skus_delete_guard');
        $this->expectException(QueryException::class);
        DB::table('skus')->where('id', $this->sku->id)->delete();
    }

    public function test_draft_zero_quantity_order_rows_also_protect_the_sku(): void
    {
        $this->addOrder();
        Order::query()->update(['status' => 'draft']);
        OrderItem::query()->update(['quantity' => 0, 'line_total' => 0]);
        $this->expectException(DomainException::class);
        $this->sku->delete();
    }

    public function test_raw_component_deletion_cannot_change_an_ordered_assortment(): void
    {
        $pack = Sku::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'sku_code' => 'PACK', 'sku_name' => 'AUSTIN PACK', 'type' => 'assortment']);
        ItemAssortment::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'assortment_sku_id' => $pack->id, 'component_sku_id' => $this->sku->id, 'quantity' => 5]);
        $this->addOrder($pack);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('CATALOG_DELETE_BLOCKED');
        DB::table('skus')->where('id', $this->sku->id)->delete();
    }

    public function test_turning_visibility_off_allows_deleting_an_unordered_model(): void
    {
        $this->product->update(['visible_to_partners' => true]);
        $this->product->update(['visible_to_partners' => false]);
        $this->assertSame(1, app(CatalogDeletionService::class)->delete([$this->product]));
        $this->assertNull($this->sku->fresh());
        $this->assertNull($this->color->fresh());
    }

    #[DataProvider('entities')]
    public function test_ordered_assortment_also_protects_its_components(string $entity): void
    {
        $pack = Sku::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'sku_code' => 'PACK', 'sku_name' => 'AUSTIN PACK', 'type' => 'assortment']);
        ItemAssortment::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'assortment_sku_id' => $pack->id, 'component_sku_id' => $this->sku->id, 'quantity' => 5]);
        $this->addOrder($pack);
        $this->expectException(DomainException::class);
        app(CatalogDeletionService::class)->delete([$this->{$entity}]);
    }

    public function test_bulk_delete_is_atomic_when_later_record_is_protected(): void
    {
        $other = $this->product->replicate();
        $other->model_code = 'OTHER';
        $other->visible_to_partners = true;
        $other->save();
        try {
            app(CatalogDeletionService::class)->delete([$this->product, $other]);
            $this->fail('Whole batch must be rejected.');
        } catch (DomainException) {
            $this->assertNotNull($this->product->fresh());
            $this->assertNotNull($other->fresh());
            $this->assertNotNull($this->sku->fresh());
        }
    }

    private function admin(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
    }

    public function test_admin_single_delete_shows_notification_without_deleting_order_lines(): void
    {
        $this->admin();
        $this->addOrder();
        Livewire::test(EditProduct::class, ['record' => $this->product->getRouteKey()])
            ->callAction('delete')->assertNotified(__('catalog.delete_blocked'));
        $this->assertNotNull($this->product->fresh());
        $this->assertSame(101, OrderItem::sum('quantity'));
    }

    public function test_admin_bulk_delete_preserves_the_whole_selection(): void
    {
        $this->admin();
        $other = $this->product->replicate();
        $other->model_code = 'OTHER';
        $other->visible_to_partners = true;
        $other->save();
        Livewire::test(ListProducts::class)->callTableBulkAction('delete', [$this->product, $other])
            ->assertNotified(__('catalog.delete_blocked'));
        $this->assertNotNull($this->product->fresh());
        $this->assertNotNull($other->fresh());
    }
}

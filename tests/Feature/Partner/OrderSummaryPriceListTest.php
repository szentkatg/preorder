<?php

namespace Tests\Feature\Partner;

use App\Exports\PartnerOrderSummaryMatrixExport;
use App\Livewire\Partner\OrderSummary;
use App\Models\Brand;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ItemMainGroup;
use App\Models\Language;
use App\Models\Order;
use App\Models\OrderSheetType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerUser;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Season;
use App\Models\Size;
use App\Models\SizeRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderSummaryPriceListTest extends TestCase
{
    use RefreshDatabase;

    private PartnerUser $user;

    private PartnerAddress $address;

    private PartnerAddress $secondAddress;

    private PartnerAddress $foreignAddress;

    private Order $order;

    private Product $product;

    private PriceList $whole;

    private PriceList $dist;

    private PriceList $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        $language = Language::create(['code' => 'HU', 'name' => 'Magyar', 'active' => true]);
        session(['partner.locale' => 'hu', 'partner.language_id' => $language->id]);
        $season = Season::create(['code' => 'W27', 'name' => 'Winter', 'visible_to_partners' => true]);
        session(['partner.season_id' => $season->id]);
        $huf = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'symbol' => 'Ft', 'active' => true]);
        $eur = Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'active' => true]);
        $retail = PriceList::create(['code' => 'RETAIL-HU', 'name' => 'Retail HU', 'type' => 'retail', 'currency_id' => $huf->id, 'active' => true]);
        $retailEu = PriceList::create(['code' => 'RETAIL-EU', 'name' => 'Retail EU', 'type' => 'retail', 'currency_id' => $eur->id, 'active' => true]);
        $this->whole = PriceList::create(['code' => 'WHOLE-HU', 'name' => 'Wholesale HU', 'type' => 'wholesale', 'currency_id' => $huf->id, 'retail_price_list_id' => $retail->id, 'active' => true]);
        $this->dist = PriceList::create(['code' => 'DIST-EU', 'name' => 'Distributor EU', 'type' => 'distributor', 'currency_id' => $eur->id, 'retail_price_list_id' => $retailEu->id, 'active' => true]);
        $this->foreign = PriceList::create(['code' => 'FOREIGN', 'name' => 'Forbidden list', 'type' => 'wholesale', 'currency_id' => $huf->id, 'active' => true]);
        $partner = Partner::create(['erp_partner_code' => 'P001', 'name' => 'Owner', 'active' => true]);
        $foreignPartner = Partner::create(['erp_partner_code' => 'P002', 'name' => 'Other partner', 'active' => true]);
        $this->address = $partner->addresses()->create(['addrid' => 'A1', 'name' => 'First', 'language_id' => $language->id, 'price_list_id' => $this->whole->id, 'active' => true]);
        $this->secondAddress = $partner->addresses()->create(['addrid' => 'A2', 'name' => 'Second', 'price_list_id' => $this->dist->id, 'active' => true]);
        $this->foreignAddress = $foreignPartner->addresses()->create(['addrid' => 'B1', 'name' => 'Other', 'price_list_id' => $this->foreign->id, 'active' => true]);
        $brand = Brand::create(['code' => 'HT', 'name' => 'Heavy Tools', 'active' => true]);
        $type = OrderSheetType::create(['code' => 'T', 'name' => 'Textile', 'active' => true]);
        $group = ItemMainGroup::create(['code' => 'T01', 'name' => 'Tops', 'active' => true]);
        $size = Size::create(['code' => 'M', 'name_hu' => 'M', 'active' => true]);
        $range = SizeRange::create(['code' => 'ONE', 'matrix_group' => 'ONE', 'name_hu' => 'One size', 'active' => true]);
        $range->items()->create(['size_id' => $size->id, 'sort_order' => 1]);
        $this->product = Product::create(['model_code' => 'MODEL', 'name_hu' => 'Test product', 'season_id' => $season->id,
            'brand_id' => $brand->id, 'order_sheet_type_id' => $type->id, 'item_main_group_id' => $group->id,
            'size_range_id' => $range->id, 'catalog_group_name_hu' => 'Tops', 'active' => true, 'visible_to_partners' => true]);
        $color = Color::create(['product_id' => $this->product->id, 'code' => '01', 'name_hu' => 'BLACK', 'active' => true]);
        $sku = $color->skus()->create(['product_id' => $this->product->id, 'sku_code' => 'MODEL.M', 'sku_name' => 'Test product M', 'size_id' => $size->id, 'type' => 'piece', 'active' => true]);
        $this->order = Order::create(['season_id' => $season->id, 'partner_id' => $partner->id, 'partner_address_id' => $this->address->id,
            'brand_id' => $brand->id, 'order_sheet_type_id' => $type->id, 'reference_number' => 'SUMMARY-1',
            'price_list_id' => $this->whole->id, 'currency_id' => $huf->id, 'status' => 'draft']);
        $this->order->items()->create(['sku_id' => $sku->id, 'quantity' => 3, 'unit_price' => 90, 'line_total' => 270]);
        foreach ([[$this->whole, 100], [$retail, 200], [$this->dist, 2.5], [$retailEu, 5], [$this->foreign, 999]] as [$list, $price]) {
            PriceListItem::create(['season_id' => $season->id, 'product_id' => $this->product->id, 'price_list_id' => $list->id, 'net_price' => $price]);
        }
        $this->user = PartnerUser::create(['partner_id' => $partner->id, 'name' => 'User', 'email' => 'summary@example.test', 'password' => 'keep', 'role' => 'partner_admin', 'active' => true]);
        $this->actingAs($this->user, 'partner');
    }

    private function page()
    {
        return Livewire::withQueryParams(['orders' => (string) $this->order->id])->test(OrderSummary::class,
            ['season' => $this->order->season, 'brand' => $this->order->brand, 'orderSheetType' => $this->order->orderSheetType]);
    }

    public function test_switching_price_list_reprices_totals_retail_and_currency_without_modifying_orders(): void
    {
        $before = [];
        foreach (['orders', 'order_items', 'partner_addresses', 'price_list_items'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $page = $this->page()->assertSeeHtml('wire:model.live="selectedDisplayPriceListId"')
            ->assertSet('priceListId', $this->whole->id)->assertSet('summaryTotals.quantity', 3)
            ->assertSet('summaryTotals.wholesale_value', 300.0)->assertSet('summaryTotals.retail_value', 600.0);
        $page->set('selectedDisplayPriceListId', $this->dist->id)->assertHasNoErrors()
            ->assertSet('priceListId', $this->dist->id)->assertSet('retailPriceListId', $this->dist->retail_price_list_id)
            ->assertSet('displayCurrencySymbol', '€')->assertSet('summaryTotals.quantity', 3)
            ->assertSet('summaryTotals.wholesale_value', 7.5)->assertSet('summaryTotals.retail_value', 15.0);
        $page->set('selectedDisplayPriceListId', '')->assertHasNoErrors()->assertSet('priceListId', $this->whole->id)
            ->assertSet('displayCurrencySymbol', 'Ft')->assertSet('summaryTotals.wholesale_value', 300.0);
        foreach ($before as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson());
        }
    }

    public function test_only_authorized_active_wholesale_distributor_lists_are_offered(): void
    {
        foreach (['inactive-list', 'inactive-address', 'retail', 'outlet', 'inactive-currency'] as $code) {
            $list = PriceList::create(['code' => $code, 'name' => $code, 'type' => in_array($code, ['retail', 'outlet']) ? $code : 'wholesale',
                'currency_id' => $this->whole->currency_id, 'active' => $code !== 'inactive-list']);
            if ($code === 'inactive-currency') {
                $currency = Currency::create(['code' => 'ZZZ', 'name' => 'Disabled', 'active' => false]);
                $list->update(['currency_id' => $currency->id]);
            }
            $this->address->partner->addresses()->create(['addrid' => $code, 'name' => $code, 'price_list_id' => $list->id, 'active' => $code !== 'inactive-address']);
        }
        $this->assertEqualsCanonicalizing([$this->whole->id, $this->dist->id], $this->page()->instance()->displayPriceLists->modelKeys());
    }

    public function test_address_user_with_one_list_has_no_selector_and_cannot_force_a_switch(): void
    {
        $this->user->update(['role' => 'address_user']);
        $this->user->addresses()->attach($this->address);
        $page = $this->page()->assertDontSeeHtml('wire:model.live="selectedDisplayPriceListId"');
        $page->set('selectedDisplayPriceListId', $this->dist->id)->assertHasErrors('selectedDisplayPriceListId')
            ->assertSet('priceListId', $this->whole->id)->assertSet('summaryTotals.wholesale_value', 300.0);
    }

    public static function roles(): array
    {
        return [['partner_admin'], ['address_user'], ['sales_rep']];
    }

    #[DataProvider('roles')]
    public function test_each_role_can_use_only_the_price_lists_of_its_accessible_addresses(string $role): void
    {
        $this->user->update(['role' => $role]);
        if ($role !== 'partner_admin') {
            $this->user->addresses()->attach([$this->address->id, $this->secondAddress->id]);
        }
        $page = $this->page()->assertSeeHtml('wire:model.live="selectedDisplayPriceListId"');
        $this->assertEqualsCanonicalizing([$this->whole->id, $this->dist->id], $page->instance()->displayPriceLists->modelKeys());
        $page->set('selectedDisplayPriceListId', $this->foreign->id)->assertHasErrors('selectedDisplayPriceListId')
            ->assertSet('priceListId', $this->whole->id);
        $page->set('selectedDisplayPriceListId', $this->dist->id)->assertHasNoErrors()->assertSet('priceListId', $this->dist->id);
    }

    public function test_additional_address_grant_exposes_only_its_list_not_the_other_partners_other_addresses(): void
    {
        $this->secondAddress->update(['active' => false]);
        $this->user->additionalAddresses()->attach($this->foreignAddress);
        $otherList = PriceList::create(['code' => 'OTHER-B', 'name' => 'Other B', 'currency_id' => $this->whole->currency_id, 'type' => 'wholesale', 'active' => true]);
        $this->foreignAddress->partner->addresses()->create(['addrid' => 'B2', 'name' => 'B2', 'price_list_id' => $otherList->id, 'active' => true]);
        $this->assertEqualsCanonicalizing([$this->whole->id, $this->foreign->id], $this->page()->instance()->displayPriceLists->modelKeys());
    }

    public function test_invalid_selection_restores_previous_display_context(): void
    {
        $page = $this->page()->set('selectedDisplayPriceListId', $this->dist->id);
        foreach (['bad', -1, 999999, ['invalid']] as $id) {
            $page->set('selectedDisplayPriceListId', $id)->assertHasErrors('selectedDisplayPriceListId')
                ->assertSet('selectedDisplayPriceListId', $this->dist->id)->assertSet('priceListId', $this->dist->id)
                ->assertSet('summaryTotals.wholesale_value', 7.5);
        }
    }

    public function test_revoked_price_list_or_order_access_is_rechecked_before_export(): void
    {
        Excel::fake();
        $page = $this->page()->set('selectedDisplayPriceListId', $this->dist->id);
        $this->secondAddress->update(['active' => false]);
        $page->call('exportExcel')->assertForbidden()->assertNoFileDownloaded();
    }

    public function test_inactive_account_cannot_use_an_open_summary(): void
    {
        $page = $this->page();
        PartnerUser::whereKey($this->user->id)->update(['active' => false]);
        $page->call('exportExcel')->assertForbidden()->assertNoFileDownloaded();
    }

    public function test_removed_order_address_access_prevents_export_of_an_open_summary(): void
    {
        $this->user->update(['role' => 'address_user']);
        $this->user->addresses()->attach([$this->address->id, $this->secondAddress->id]);
        $page = $this->page();
        $this->user->addresses()->detach($this->address);
        $page->call('exportExcel')->assertForbidden()->assertNoFileDownloaded();
    }

    public function test_multiple_orders_keep_their_quantities_and_use_the_same_chosen_display_prices(): void
    {
        $second = $this->order->replicate()->fill(['reference_number' => 'SUMMARY-2', 'partner_address_id' => $this->secondAddress->id,
            'price_list_id' => $this->dist->id, 'currency_id' => $this->dist->currency_id]);
        $second->save();
        $second->items()->create(['sku_id' => $this->order->items()->first()->sku_id, 'quantity' => 2, 'unit_price' => 2, 'line_total' => 4]);
        $page = Livewire::withQueryParams(['orders' => $this->order->id.','.$second->id])->test(OrderSummary::class,
            ['season' => $this->order->season, 'brand' => $this->order->brand, 'orderSheetType' => $this->order->orderSheetType]);
        $page->assertSet('summaryTotals.quantity', 5)->assertSet('summaryTotals.wholesale_value', 500.0)
            ->set('selectedDisplayPriceListId', $this->dist->id)->assertHasNoErrors()
            ->assertSet('summaryTotals.quantity', 5)->assertSet('summaryTotals.wholesale_value', 12.5)
            ->assertSet('summaryTotals.retail_value', 25.0);
        $this->assertSame($this->whole->id, $this->order->fresh()->price_list_id);
        $this->assertSame($this->dist->id, $second->fresh()->price_list_id);
    }

    public function test_export_uses_selected_prices_retail_and_currency_and_default_exports_stay_unchanged(): void
    {
        $defaultExport = new PartnerOrderSummaryMatrixExport($this->order->newCollection([$this->order]));
        $defaultRows = $defaultExport->array();
        $this->assertEquals(100, collect($defaultRows)->first(fn ($row) => ($row[2] ?? null) === 'MODEL')[6]);
        Excel::fake();
        $this->page()->set('selectedDisplayPriceListId', $this->dist->id)->call('exportExcel');
        Excel::assertDownloaded($defaultExport->filename(), function (PartnerOrderSummaryMatrixExport $export): bool {
            $rows = $export->array();
            $row = collect($rows)->first(fn ($row) => ($row[2] ?? null) === 'MODEL');
            $this->assertEquals(2.5, $row[6]);
            $this->assertEquals(5, $row[7]);
            $header = collect($rows)->first(fn ($row) => ($row[1] ?? null) === __('partner.price_list'));
            $this->assertSame('Distributor EU', $header[2]);
            $this->assertSame('EUR', $header[4]);

            return true;
        });
        $this->assertSame($this->whole->id, $this->order->fresh()->price_list_id);
        $this->assertEquals(90, $this->order->items()->first()->unit_price);
    }

    public static function lockedFields(): array
    {
        return [['priceListId'], ['retailPriceListId'], ['displayCurrencySymbol'], ['orders']];
    }

    #[DataProvider('lockedFields')]
    public function test_derived_price_state_and_selected_orders_cannot_be_forged(string $field): void
    {
        $page = $this->page();
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set($field, $field === 'orders' ? [] : ($field === 'displayCurrencySymbol' ? 'FAKE' : $this->foreign->id));
    }

    public function test_price_switch_loads_prices_in_one_batch_and_return_link_opens_the_order_list_tab(): void
    {
        $page = $this->page()->assertSee(__('partner.back_to_orders'))->assertSeeHtml('data-back-to-orders')
            ->assertSeeHtml(route('partner.orders.select', ['tab' => 'summary']));
        $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*>\s*←?\s*Katalóguscsoportok\s*<\/a>/u', $page->html());
        DB::enableQueryLog();
        $page->set('selectedDisplayPriceListId', $this->dist->id)->assertHasNoErrors();
        $priceQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'price_list_items'));
        DB::disableQueryLog();
        $this->assertCount(1, $priceQueries);
    }

    public function test_summary_price_selection_and_return_navigation_are_translated(): void
    {
        session(['partner.locale' => 'en']);
        $this->page()->assertSee('Summary price list')->assertSee('Back to orders')
            ->assertDontSee('summary_price_list_label')->assertDontSee('summary_price_list_hint')
            ->set('selectedDisplayPriceListId', $this->foreign->id)->assertHasErrors('selectedDisplayPriceListId')
            ->assertSee('This price list is not available.');
    }
}

<?php

namespace Tests\Feature\Partner;

use App\Exports\SalesRepSummaryExport;
use App\Livewire\Partner\SalesRepOrderSummary;
use App\Models\Brand;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\ItemAssortment;
use App\Models\ItemMainGroup;
use App\Models\Language;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSheetType;
use App\Models\OrderType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerUser;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Season;
use App\Models\Size;
use App\Models\Sku;
use App\Models\Translation;
use App\Services\LanguageResolver;
use App\Services\Partner\SalesRepOrderSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class OrderSummaryFiltersTest extends TestCase
{
    use RefreshDatabase;

    private PartnerUser $user;

    private Season $season;

    private Brand $brand;

    private OrderSheetType $type;

    private array $partners = [];

    private array $addresses = [];

    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        session(['partner.locale' => 'hu']);
        Cache::flush();
        $this->season = Season::create(['code' => 'W27', 'name' => 'Tél', 'visible_to_partners' => true]);
        $this->brand = Brand::create(['code' => 'HT', 'name' => 'Heavy Tools']);
        $this->type = OrderSheetType::create(['code' => 'BAG', 'name' => 'Táska']);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'symbol' => 'Ft']);
        $list = PriceList::create(['code' => 'WHOLE', 'name' => 'Nagyker', 'type' => 'wholesale', 'currency_id' => $currency->id]);
        foreach (['P000444' => 'Első képviselő', 'P000555' => 'Második képviselő', 'P000666' => 'Tiltott képviselő'] as $code => $name) {
            Partner::create(['erp_partner_code' => $code, 'name' => $name]);
        }
        foreach (['a' => 'P000444', 'b' => 'P000555', 'c' => null, 'denied' => 'P000666'] as $key => $code) {
            $partner = $this->partners[$key] = Partner::create(['erp_partner_code' => 'CUSTOMER-'.$key,
                'name' => 'Partner '.$key, 'sales_rep_erp_partner_code' => $code]);
            $this->addresses[$key] = PartnerAddress::create(['partner_id' => $partner->id, 'addrid' => $key, 'name' => 'Cím '.$key]);
        }
        $this->user = PartnerUser::create(['partner_id' => $this->partners['c']->id, 'role' => 'sales_rep',
            'name' => 'Képviselő', 'email' => 'summary@example.test', 'password' => 'password', 'active' => true]);
        $this->user->partners()->attach(collect($this->partners)->except('denied')->pluck('id'));
        $this->actingAs($this->user, 'partner');
        session(['partner.season_id' => $this->season->id]);

        $group = ItemMainGroup::create(['code' => 'BAG', 'name' => 'Táska']);
        $product = Product::create(['visible_to_partners' => true, 'season_id' => $this->season->id, 'item_main_group_id' => $group->id,
            'model_code' => 'B01W27', 'name_hu' => 'EMIRO', 'brand_id' => $this->brand->id, 'order_sheet_type_id' => $this->type->id]);
        $color = Color::create(['product_id' => $product->id, 'code' => '01', 'name_hu' => 'BLACK']);
        $size = Size::create(['code' => 'ONE', 'name_hu' => 'ONE']);
        $sku = Sku::create(['product_id' => $product->id, 'color_id' => $color->id, 'size_id' => $size->id,
            'sku_code' => 'B01W27-01', 'sku_name' => 'EMIRO', 'type' => 'piece']);
        PriceListItem::create(['price_list_id' => $list->id, 'season_id' => $this->season->id, 'product_id' => $product->id, 'net_price' => 100]);
        foreach (['a-draft' => ['a', 'draft', 2], 'a-submitted' => ['a', 'submitted', 3], 'a-editing' => ['a', 'editing', 4],
            'b-draft' => ['b', 'draft', 5], 'b-submitted' => ['b', 'submitted', 6], 'c-empty' => ['c', 'draft', 0],
            'denied' => ['denied', 'submitted', 99]] as $key => [$partnerKey, $status, $quantity]) {
            $order = $this->orders[$key] = Order::create(['season_id' => $this->season->id, 'brand_id' => $this->brand->id,
                'order_sheet_type_id' => $this->type->id, 'partner_id' => $this->partners[$partnerKey]->id,
                'partner_address_id' => $this->addresses[$partnerKey]->id, 'reference_number' => $key, 'status' => $status,
                'price_list_id' => $list->id, 'currency_id' => $currency->id]);
            OrderItem::create(['order_id' => $order->id, 'sku_id' => $sku->id, 'quantity' => $quantity, 'unit_price' => 100, 'line_total' => $quantity * 100]);
        }
    }

    private function ids($page): array
    {
        return $page->instance()->filteredSalesRepOrderSummaries->pluck('order_id')->sort()->values()->all();
    }

    private function expectedIds(array $keys): array
    {
        return collect($keys)->map(fn ($key) => $this->orders[$key]->id)->sort()->values()->all();
    }

    private function representativeCell($page, string $orderKey): string
    {
        $html = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $html->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($html);
        $cells = $xpath->query('//tr[@*[name()="wire:key"]="summary-order-row-'.$this->orders[$orderKey]->id.'"]/td[@data-order-sales-representative]');
        $this->assertSame(1, $cells->length);

        return trim($cells->item(0)->textContent);
    }

    public function test_order_rows_display_the_partners_representative_and_handle_missing_names_and_assignments(): void
    {
        $this->partners['b']->update(['sales_rep_erp_partner_code' => 'REP-UNKNOWN']);
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');

        $this->assertSame('P000444 – Első képviselő', $this->representativeCell($page, 'a-draft'));
        $this->assertSame('P000444 – Első képviselő', $this->representativeCell($page, 'a-submitted'));
        $this->assertSame('REP-UNKNOWN', $this->representativeCell($page, 'b-draft'));
        $this->assertSame('—', $this->representativeCell($page, 'c-empty'));
        $page->assertDontSee('Tiltott képviselő')->assertDontSee('P000666');
        $page->set('summarySalesRepCode', 'P000444');
        $this->assertSame($this->expectedIds(['a-draft', 'a-submitted', 'a-editing']), $this->ids($page));
        $this->assertSame('P000444 – Első képviselő', $this->representativeCell($page, 'a-draft'));
    }

    public function test_summary_loads_on_first_tab_open_and_keeps_filters_and_selection_on_repeated_opens(): void
    {
        $page = Livewire::test(SalesRepOrderSummary::class)->assertSet('summaryLoaded', false)
            ->assertDontSeeHtml('wire:init="loadSummary"')
            ->dispatch('order-summary-tab-opened')->assertSet('summaryLoaded', true)
            ->set('summarySearch', 'Partner a')->set('summaryStatus', 'draft');
        $ids = $page->instance()->filteredSalesRepOrderSummaries->pluck('order_id')->map(fn ($id) => (string) $id)->all();
        $this->assertNotEmpty($ids);
        $page->set('selectedSummaryOrderIds', $ids);
        $this->mock(SalesRepOrderSummaryService::class)->shouldNotReceive('build');
        $page->dispatch('order-summary-tab-opened')->assertSet('summarySearch', 'Partner a')
            ->assertSet('summaryStatus', 'draft')->assertSet('selectedSummaryOrderIds', $ids);
        $this->assertSame($ids, $page->instance()->filteredSalesRepOrderSummaries->pluck('order_id')->map(fn ($id) => (string) $id)->all());
    }

    public function test_order_change_events_do_not_load_an_unopened_summary(): void
    {
        $this->mock(SalesRepOrderSummaryService::class)->shouldNotReceive('build');
        Livewire::test(SalesRepOrderSummary::class)->dispatch('order-summary-changed')
            ->assertSet('summaryLoaded', false);
    }

    public function test_initially_active_list_requests_a_deferred_load_and_other_tabs_do_not(): void
    {
        $this->mock(SalesRepOrderSummaryService::class)->shouldNotReceive('build');
        Livewire::test(SalesRepOrderSummary::class, ['loadOnInit' => true])->assertSet('summaryLoaded', false)
            ->assertSeeHtml('wire:init="openSummaryTab"');
        Livewire::test(SalesRepOrderSummary::class, ['loadOnInit' => false])->assertSet('summaryLoaded', false)
            ->assertDontSeeHtml('wire:init="openSummaryTab"');
    }

    public function test_empty_order_summary_displays_a_clear_message_after_opening_the_tab(): void
    {
        $this->user->partners()->detach();
        $this->user->addresses()->detach();
        Livewire::test(SalesRepOrderSummary::class)->dispatch('order-summary-tab-opened')
            ->assertSet('summaryLoaded', true)->assertSee(__('partner.no_orders'));
    }

    public function test_representative_column_uses_the_current_name_after_a_master_data_change(): void
    {
        Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        Partner::where('erp_partner_code', 'P000444')->update(['name' => 'Frissített képviselő']);
        $page = Livewire::test(SalesRepOrderSummary::class)->set('summaryLoaded', true);

        $this->assertSame('P000444 – Frissített képviselő', $this->representativeCell($page, 'a-draft'));
        $this->assertCount(6, $this->ids($page));
    }

    public function test_status_filter_supports_draft_submitted_and_legacy_editing_orders(): void
    {
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->assertCount(6, $this->ids($page));
        foreach (['draft' => ['a-draft', 'b-draft', 'c-empty'], 'submitted' => ['a-submitted', 'b-submitted'], 'editing' => ['a-editing']] as $status => $keys) {
            $page->set('summaryStatus', $status);
            $this->assertSame($this->expectedIds($keys), $this->ids($page));
        }
        $page->set('summaryStatus', '');
        $this->assertCount(6, $this->ids($page));
    }

    public function test_representative_comes_from_partner_master_not_the_assigned_login_user(): void
    {
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')
            ->assertSee('P000444 – Első képviselő')->assertSee('P000555 – Második képviselő')
            ->assertDontSee('Tiltott képviselő')->assertDontSee('P000666');
        $page->set('summarySalesRepCode', 'P000444');
        $this->assertSame($this->expectedIds(['a-draft', 'a-submitted', 'a-editing']), $this->ids($page));
        $page->set('summarySalesRepCode', 'P000555');
        $this->assertSame($this->expectedIds(['b-draft', 'b-submitted']), $this->ids($page));
        $page->set('summarySalesRepCode', 'P000666');
        $this->assertSame([], $this->ids($page));
        $page->set('summarySalesRepCode', '');
        $this->assertCount(6, $this->ids($page));
    }

    public function test_loaded_status_has_its_own_label_and_can_be_filtered_in_the_order_list(): void
    {
        $this->orders['a-submitted']->update(['status' => 'loaded']);
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')->assertSee('Betöltve')
            ->set('summaryStatus', 'loaded');
        $this->assertSame($this->expectedIds(['a-submitted']), $this->ids($page));
        $this->assertSame('Betöltve', $page->instance()->filteredSalesRepOrderSummaries->first()['status_label']);
    }

    public function test_filters_combine_with_existing_filters_and_do_not_recalculate_order_items(): void
    {
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->mock(SalesRepOrderSummaryService::class)->shouldNotReceive('build');
        $page->set('summaryBrandId', $this->brand->id)
            ->set('summaryOrderSheetTypeId', $this->type->id)->set('summaryCurrency', 'Ft')
            ->set('summaryFilledFilter', 'filled')->set('summarySearch', 'Partner a')
            ->set('summaryStatus', 'submitted')->set('summarySalesRepCode', 'P000444');
        $this->assertSame($this->expectedIds(['a-submitted']), $this->ids($page));
        $rows = $page->instance()->filteredSalesRepOrderSummaries;
        $this->assertSame(3, $rows->sum('quantity'));
        $this->assertEquals(300, $rows->sum('wholesale_value_huf'));
        $page->set('summaryFilledFilter', 'empty');
        $this->assertSame([], $this->ids($page));
        $page->set('summaryStatus', '')->set('summarySalesRepCode', '')->set('summarySearch', '');
        $this->assertSame($this->expectedIds(['c-empty']), $this->ids($page));
    }

    public function test_selection_is_cleared_on_filter_change_and_select_all_only_selects_matching_orders(): void
    {
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')->call('selectAllSummaryOrders');
        $this->assertCount(6, $page->get('selectedSummaryOrderIds'));
        $page->set('summaryStatus', 'submitted')->assertSet('selectedSummaryOrderIds', [])->call('selectAllSummaryOrders');
        $this->assertEqualsCanonicalizing(array_map('strval', $this->expectedIds(['a-submitted', 'b-submitted'])), $page->get('selectedSummaryOrderIds'));
        $page->set('summarySalesRepCode', 'P000555')->assertSet('selectedSummaryOrderIds', [])->call('selectAllSummaryOrders');
        $page->assertSet('selectedSummaryOrderIds', [(string) $this->orders['b-submitted']->id]);
    }

    public function test_filters_are_restored_and_can_be_cleared_on_returning_to_the_page(): void
    {
        Livewire::test(SalesRepOrderSummary::class)->set('summaryStatus', 'draft')->set('summarySalesRepCode', 'P000444');
        $this->assertSame('draft', session('order_selector.summary_filters.status'));
        $this->assertSame('P000444', session('order_selector.summary_filters.sales_rep_code'));
        $page = Livewire::test(SalesRepOrderSummary::class)->assertSet('summaryStatus', 'draft')
            ->assertSet('summarySalesRepCode', 'P000444')->call('loadSummary');
        $this->assertSame($this->expectedIds(['a-draft']), $this->ids($page));
        $page->set('summaryStatus', '')->set('summarySalesRepCode', '');
        $reopened = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->assertCount(6, $this->ids($reopened));
    }

    public function test_excel_export_only_contains_filtered_orders_and_totals(): void
    {
        $this->freezeTime();
        Excel::fake();
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')
            ->set('summarySalesRepCode', 'P000555')->set('summaryStatus', 'submitted');
        $page->call('exportSalesRepSummary');
        Excel::assertDownloaded(__('partner.sales_rep_export_filename').'-'.now()->format('Ymd-His').'.xlsx', function (SalesRepSummaryExport $export): bool {
            $rows = $export->collection()->values();
            $this->assertSame('b-submitted', $rows[0][6]);
            $this->assertSame(6, $rows[0][10]);
            $this->assertEquals(600, $rows->last()[13]);
            $this->assertCount(4, $rows);

            return true;
        });
    }

    public function test_partner_admin_and_address_user_cannot_expand_access_using_filters(): void
    {
        foreach (['partner_admin', 'address_user'] as $role) {
            session()->forget('order_selector.summary_filters');
            $user = PartnerUser::create(['partner_id' => $this->partners['a']->id, 'role' => $role, 'name' => $role,
                'email' => $role.'@example.test', 'password' => 'password', 'active' => true]);
            $user->addresses()->attach($this->addresses['a']->id);
            $this->actingAs($user, 'partner');
            $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')
                ->assertSee('Első képviselő')->assertDontSee('Második képviselő')->assertDontSee('Tiltott képviselő');
            $this->assertSame($this->expectedIds(['a-draft', 'a-submitted', 'a-editing']), $this->ids($page));
            $page->set('summarySalesRepCode', 'P000555');
            $this->assertSame([], $this->ids($page));
            $page->call('openSummaryOrder', $this->orders['b-submitted']->id)->assertForbidden();
        }
    }

    public function test_revoked_access_cannot_leak_cached_rows_or_representative_options(): void
    {
        Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->user->partners()->detach($this->partners['b']->id);
        $page = Livewire::test(SalesRepOrderSummary::class)->set('summaryLoaded', true)
            ->assertDontSee('Második képviselő')->assertDontSee('b-submitted');
        $this->assertSame($this->expectedIds(['a-draft', 'a-submitted', 'a-editing', 'c-empty']), $this->ids($page));
    }

    public function test_filters_are_translated_in_english_and_hungarian(): void
    {
        foreach (['hu' => ['Minden rendelésstátusz', 'Minden területi képviselő'], 'en' => ['All order statuses', 'All sales representatives']] as $locale => [$status, $rep]) {
            session(['partner.locale' => $locale]);
            $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')->assertSee($status)->assertSee($rep)
                ->assertSee('<th class="bg-white px-3 py-2">'.__('partner.sales_representative').'</th>', false);
            $this->assertSame('P000444 – Első képviselő', $this->representativeCell($page, 'a-draft'));
        }
    }

    public function test_representative_filter_and_partner_search_have_swapped_positions(): void
    {
        $html = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')->html();
        preg_match_all('/wire:model\.live(?:\.debounce\.300ms)?="(summary[^"]+)"/', $html, $matches);
        $this->assertSame([
            'summarySalesRepCode', 'summaryBrandId', 'summaryOrderSheetTypeId',
            'summaryCurrency', 'summaryFilledFilter', 'summaryStatus', 'summarySearch',
        ], $matches[1]);
    }

    public function test_address_codes_are_displayed_before_addresses_and_can_be_searched(): void
    {
        $this->addresses['a']->update(['addrid' => '00012345', 'city' => 'Kőszeg', 'street' => 'Rákóczi utca']);
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')
            ->assertSee('Címkód')->assertSee('00012345')->assertSee('Rendelés importálása');
        $html = $page->html();
        $this->assertMatchesRegularExpression('/data-order-address-code>\s*00012345\s*<\/td>\s*<td[^>]*>\s*Cím a/s', $html);
        foreach (['012345', 'Kőszeg', 'Rákóczi'] as $search) {
            $page->set('summarySearch', $search);
            $this->assertSame($this->expectedIds(['a-draft', 'a-submitted', 'a-editing']), $this->ids($page));
        }
        $page->call('selectAllSummaryOrders');
        $this->assertCount(3, $page->get('selectedSummaryOrderIds'));
        $page->set('summarySearch', 'denied');
        $this->assertSame([], $this->ids($page));
    }

    private function summaryRow($page, string $key = 'a-draft'): array
    {
        return $page->instance()->salesRepOrderSummaries->firstWhere('order_id', $this->orders[$key]->id);
    }

    public function test_reopening_and_filtering_reuse_totals_but_bulk_item_updates_refresh_them(): void
    {
        $aggregations = 0;
        DB::listen(function ($query) use (&$aggregations): void {
            if (str_contains($query->sql, 'SUM(') && str_contains($query->sql, 'order_items')) {
                $aggregations++;
            }
        });
        $first = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->assertSame(2, $this->summaryRow($first)['quantity']);
        $this->assertSame(1, $aggregations);
        $second = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')->set('summarySearch', 'Partner a');
        $this->assertSame(2, $this->summaryRow($second)['quantity']);
        $this->assertSame(1, $aggregations);
        DB::table('order_items')->where('order_id', $this->orders['a-draft']->id)->update(['quantity' => 7]);
        $second->set('summarySearch', '');
        $this->assertSame(7, $this->summaryRow($second)['quantity']);
        $this->assertSame(700.0, $this->summaryRow($second)['wholesale_value']);
        $this->assertSame(2, $aggregations);
    }

    public function test_current_prices_statuses_addresses_and_exchange_rates_invalidate_cached_rows(): void
    {
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        DB::table('price_list_items')->update(['net_price' => 125]);
        $page->set('summarySearch', 'Partner a');
        $this->assertSame(250.0, $this->summaryRow($page)['wholesale_value']);
        DB::table('orders')->where('id', $this->orders['a-draft']->id)->update(['status' => 'submitted']);
        DB::table('partner_addresses')->where('id', $this->addresses['a']->id)->update(['name' => 'Új címnév']);
        $currencyId = $this->orders['a-draft']->currency_id;
        ExchangeRate::create(['season_id' => $this->season->id, 'currency_id' => $currencyId, 'rate_to_huf' => 2, 'active' => true]);
        $page->set('summarySearch', '');
        $row = $this->summaryRow($page);
        $this->assertSame('submitted', $row['status']);
        $this->assertSame('Új címnév', $row['address_name']);
        $this->assertSame(500.0, $row['wholesale_value_huf']);
        DB::table('exchange_rates')->update(['rate_to_huf' => 3]);
        $page->set('summarySearch', 'Partner a');
        $this->assertSame(750.0, $this->summaryRow($page)['wholesale_value_huf']);
    }

    public function test_cache_expiry_rebuilds_instead_of_showing_an_empty_list(): void
    {
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->travel(6)->minutes();
        $page->set('summarySearch', 'Partner a');
        $this->assertSame(2, $this->summaryRow($page)['quantity']);
        $this->assertCount(3, $this->ids($page));
    }

    public function test_granting_an_existing_address_adds_rows_without_reusing_a_narrower_cache(): void
    {
        Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->user->addresses()->attach($this->addresses['denied']->id);
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $this->assertContains($this->orders['denied']->id, $this->ids($page));
    }

    public function test_sql_totals_preserve_pack_contents_prices_empty_orders_and_missing_prices(): void
    {
        $order = $this->orders['a-draft'];
        $piece = $order->items()->first()->sku;
        $pack = Sku::create(['product_id' => $piece->product_id, 'color_id' => $piece->color_id, 'size_id' => $piece->size_id,
            'sku_code' => 'PACK', 'sku_name' => 'Pack', 'type' => 'assortment']);
        ItemAssortment::create(['product_id' => $piece->product_id, 'color_id' => $piece->color_id,
            'assortment_sku_id' => $pack->id, 'component_sku_id' => $piece->id, 'quantity' => 6]);
        $secondPiece = Sku::create(['product_id' => $piece->product_id, 'color_id' => $piece->color_id, 'size_id' => $piece->size_id,
            'sku_code' => 'SECOND', 'sku_name' => 'Second component', 'type' => 'piece']);
        ItemAssortment::create(['product_id' => $piece->product_id, 'color_id' => $piece->color_id,
            'assortment_sku_id' => $pack->id, 'component_sku_id' => $secondPiece->id, 'quantity' => 2]);
        OrderItem::create(['order_id' => $order->id, 'sku_id' => $pack->id, 'quantity' => 3, 'unit_price' => 999, 'line_total' => 2997]);
        $list = $order->priceList;
        $retail = PriceList::create(['code' => 'RETAIL', 'name' => 'Retail', 'type' => 'retail', 'currency_id' => $list->currency_id]);
        $list->update(['retail_price_list_id' => $retail->id]);
        PriceListItem::create(['price_list_id' => $retail->id, 'season_id' => $this->season->id, 'product_id' => $piece->product_id, 'net_price' => 250.50]);
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary');
        $row = $this->summaryRow($page);
        $this->assertSame(26, $row['quantity']);
        $this->assertSame(2600.0, $row['wholesale_value']);
        $this->assertSame(6513.0, $row['retail_value']);
        $this->assertSame(0, $this->summaryRow($page, 'c-empty')['quantity']);
        DB::table('price_list_items')->where('price_list_id', $list->id)->delete();
        $page->set('summarySearch', 'Partner a');
        $this->assertSame(26, $this->summaryRow($page)['quantity']);
        $this->assertSame(0.0, $this->summaryRow($page)['wholesale_value']);
        DB::table('item_assortments')->where('component_sku_id', $piece->id)->update(['quantity' => 4]);
        $page->set('summarySearch', '');
        $this->assertSame(20, $this->summaryRow($page)['quantity']);
        DB::table('item_assortments')->update(['quantity' => 0]);
        $page->set('summarySearch', 'Partner a');
        $this->assertSame(5, $this->summaryRow($page)['quantity']);
    }

    public function test_translation_queries_are_bounded_by_distinct_types_not_order_count(): void
    {
        $language = Language::firstOrCreate(['code' => 'HU'], ['name' => 'Magyar', 'active' => true]);
        $language->update(['active' => true]);
        session(['partner.language_id' => $language->id]);
        $type = OrderType::where('code', 'VRELO')->firstOrFail();
        DB::table('orders')->update(['order_type_id' => $type->id]);
        for ($index = 0; $index < 30; $index++) {
            $copy = $this->orders['a-draft']->replicate();
            $copy->reference_number = 'PERF-'.$index;
            $copy->order_type_id = $type->id;
            $copy->save();
        }
        $queries = 0;
        $statements = [];
        DB::listen(function ($event) use (&$queries, &$statements): void {
            if (str_contains($event->sql, 'from "translations"') || str_contains($event->sql, 'from "languages"')) {
                $queries++;
                $statements[] = $event->sql;
            }
        });
        $component = new SalesRepOrderSummary;
        $orders = $component->getAccessibleOrdersProperty();
        $queries = 0;
        $statements = [];
        $rows = app(SalesRepOrderSummaryService::class)->build($orders);
        $this->assertCount(36, $rows);
        // CLI requests can probe browser-language fallbacks before HU; the bound
        // remains constant for two distinct labels, regardless of the 36 orders.
        $this->assertLessThanOrEqual(8, $queries, implode("\n", $statements));
    }

    public function test_translation_edits_and_language_changes_do_not_reuse_stale_labels(): void
    {
        $hu = Language::firstOrCreate(['code' => 'HU'], ['name' => 'Magyar', 'active' => true]);
        $en = Language::firstOrCreate(['code' => 'EN'], ['name' => 'English', 'active' => true]);
        $hu->update(['active' => true]);
        $en->update(['active' => true]);
        $languageForRequest = $hu;
        $this->mock(LanguageResolver::class)->shouldReceive('resolve')->andReturnUsing(function () use (&$languageForRequest) {
            return $languageForRequest;
        });
        foreach ([$hu->id => 'HU táska', $en->id => 'EN bags'] as $languageId => $value) {
            Translation::updateOrCreate(['entity' => 'order_sheet_type', 'entity_code' => $this->type->code,
                'field' => 'name', 'language_id' => $languageId], ['value' => $value]);
        }
        session(['partner.language_id' => $hu->id]);
        $page = Livewire::test(SalesRepOrderSummary::class)->call('loadSummary')->assertSee('HU táska');
        DB::table('translations')->where('entity', 'order_sheet_type')->where('language_id', $hu->id)->update(['value' => 'Javított táska']);
        $page->set('summarySearch', 'Partner a')->assertSee('Javított táska')->assertDontSee('HU táska');
        session(['partner.language_id' => $en->id]);
        $languageForRequest = $en;
        $page->dispatch('partner-interface-language-changed', locale: 'hu')->assertSee('EN bags')->assertDontSee('Javított táska');
    }
}

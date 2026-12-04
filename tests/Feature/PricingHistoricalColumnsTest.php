<?php

namespace Tests\Feature;

use App\Filament\Pages\PricingForeignRetailCalculations;
use App\Filament\Pages\PricingHufRetailCalculations;
use App\Filament\Pages\PricingProductOverview;
use App\Models\Currency;
use App\Models\ItemMainGroup;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use App\Models\Product;
use App\Models\ProductPurchasePrice;
use App\Models\Season;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Pricing\PricingMultiplierAverage;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PricingHistoricalColumnsTest extends TestCase
{
    use RefreshDatabase;

    private const HISTORY = ['previous_season_price', 'previous_season_purchase_price', 'previous_season_purchase_currency',
        'current_season_purchase_price', 'current_season_purchase_currency'];

    private Currency $currency;

    private PricingCalculationRow $row;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $current = Season::create(['code' => 'W27', 'name' => 'Tél 27']);
        $previous = Season::create(['code' => 'W26', 'name' => 'Tél 26']);
        $group = ItemMainGroup::create(['code' => 'B01', 'name' => 'Táskák']);
        $this->currency = Currency::create(['code' => 'HUF', 'name' => 'Forint']);
        $list = PriceList::create(['code' => 'RH', 'name' => 'Kisker', 'type' => 'retail', 'currency_id' => $this->currency->id, 'active' => true]);
        $project = PricingProject::create(['name' => 'Projekt', 'season_id' => $current->id, 'status' => 'active', 'active' => true]);
        $product = Product::create(['season_id' => $current->id, 'model_code' => 'NEW', 'name_hu' => 'PEAK27', 'item_main_group_id' => $group->id]);
        $prior = Product::create(['season_id' => $previous->id, 'model_code' => 'OLD', 'name_hu' => 'PEAKW26', 'item_main_group_id' => $group->id]);
        PriceListItem::create(['price_list_id' => $list->id, 'season_id' => $previous->id, 'product_id' => $prior->id, 'net_price' => 9990]);
        $usd = Currency::create(['code' => 'USD', 'name' => 'Dollar']);
        $supplier = Supplier::create(['erp_partner_code' => 'SUP', 'name' => 'Beszállító']);
        foreach ([$product->id => 8, $prior->id => 5] as $id => $price) {
            $offer = ProductPurchasePrice::create(['product_id' => $id, 'currency_id' => $usd->id,
                'supplier_id' => $supplier->getKey(), 'purchase_price' => $price, 'active' => true]);
            if ($id === $product->id) {
                $currentOffer = $offer;
            }
        }
        $this->row = PricingCalculationRow::create(['pricing_project_id' => $project->id, 'product_id' => $product->id,
            'price_list_id' => $list->id, 'currency_id' => $this->currency->id, 'price_type' => 'retail',
            'calculated_price' => 12990, 'base_price' => 3000, 'product_purchase_price_id' => $currentOffer->getKey()]);
    }

    private function page(array $visible = [], string $class = PricingHufRetailCalculations::class)
    {
        $page = Livewire::test($class);
        $state = $page->instance()->tableColumns;
        foreach ($state as &$column) {
            if (in_array($column['name'], self::HISTORY, true)) {
                $column['isToggled'] = in_array($column['name'], $visible, true);
            }
        }
        unset($column);

        return $page->call('applyTableColumnManager', $state)->assertHasNoErrors();
    }

    public function test_hidden_history_is_not_selected_or_loaded_when_filtering_normal_fields(): void
    {
        $page = $this->page()->searchTableColumns(['product.model_code' => 'NEW'])->assertCountTableRecords(1);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $record = $page->instance()->getFilteredTableQuery()->sole();
            foreach (self::HISTORY as $field) {
                $this->assertArrayNotHasKey($field, $record->getAttributes());
            }
            $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
            $this->assertStringNotContainsString('price_list_items', $sql);
            $this->assertStringNotContainsString('product_purchase_prices', $sql);
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_current_price_loads_its_currency_but_not_any_previous_season_data(): void
    {
        $page = $this->page(['current_season_purchase_price']);
        $query = $page->instance()->getFilteredTableQuery();
        $sql = $query->toSql();
        $this->assertStringNotContainsString('comparison_prior', $sql);
        $this->assertStringNotContainsString('price_list_items', $sql);
        $record = $query->sole();
        $this->assertEquals(8, $record->current_season_purchase_price);
        $this->assertSame('USD', $record->current_season_purchase_currency);
        $this->assertArrayNotHasKey('previous_season_purchase_price', $record->getAttributes());
    }

    public function test_previous_purchase_loads_its_currency_without_a_retail_price_lookup(): void
    {
        $page = $this->page(['previous_season_purchase_price']);
        $query = $page->instance()->getFilteredTableQuery();
        $this->assertStringNotContainsString('price_list_items', $query->toSql());
        $record = $query->sole();
        $this->assertEquals(5, $record->previous_season_purchase_price);
        $this->assertSame('USD', $record->previous_season_purchase_currency);
        $this->assertArrayNotHasKey('current_season_purchase_price', $record->getAttributes());
    }

    public function test_counts_and_averages_do_not_load_display_projections_even_when_visible(): void
    {
        $page = $this->page(self::HISTORY);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->assertSame(1, $page->instance()->getFilteredTableQuery()->count());
            $average = PricingMultiplierAverage::calculate($page->instance()->getFilteredTableQuery(), 'calculated_price', 'base_price');
            $this->assertEqualsWithDelta(4.33, $average, .00001);
            $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
            $this->assertStringNotContainsString('price_list_items', $sql);
            $this->assertStringNotContainsString('product_purchase_prices', $sql);
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_a_hidden_but_active_column_filter_keeps_its_required_fields(): void
    {
        $page = $this->page()->searchTableColumns(['previous_season_purchase_price' => '5'])->assertCountTableRecords(1);
        $record = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertEquals(5, $record->previous_season_purchase_price);
        $this->assertSame('USD', $record->previous_season_purchase_currency);
        $this->assertArrayNotHasKey('previous_season_price', $record->getAttributes());
        $this->assertEqualsWithDelta(4.33, PricingMultiplierAverage::calculate($page->instance()->getFilteredTableQuery(), 'calculated_price', 'base_price'), .00001);
        $page->searchTableColumns(['previous_season_purchase_price' => '123'])->assertCountTableRecords(0);
    }

    public function test_hidden_previous_retail_price_search_keeps_only_the_needed_history(): void
    {
        $page = $this->page()->searchTableColumns(['previous_season_price' => '9990'])->assertCountTableRecords(1);
        $query = $page->instance()->getFilteredTableQuery();
        $this->assertStringNotContainsString('product_purchase_prices', $query->toSql());
        $record = $query->sole();
        $this->assertEquals(9990, $record->previous_season_price);
        $this->assertEqualsWithDelta(4.33, PricingMultiplierAverage::calculate($page->instance()->getFilteredTableQuery(), 'calculated_price', 'base_price'), .00001);
        $page->searchTableColumns([]);
        $this->assertArrayNotHasKey('previous_season_price', $page->instance()->getFilteredTableQuery()->sole()->getAttributes());
    }

    public function test_currency_only_visibility_does_not_add_an_unused_price_projection(): void
    {
        $page = $this->page(['previous_season_purchase_currency']);
        $record = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertSame('USD', $record->previous_season_purchase_currency);
        $this->assertArrayNotHasKey('previous_season_purchase_price', $record->getAttributes());
        $this->assertArrayNotHasKey('previous_season_price', $record->getAttributes());
    }

    public function test_overview_also_skips_and_can_reenable_the_previous_purchase_price(): void
    {
        PricingCalculationRow::create(['pricing_project_id' => $this->row->pricing_project_id, 'product_id' => $this->row->product_id,
            'price_type' => 'cost', 'currency_id' => $this->currency->id, 'calculated_price' => 3000]);
        $page = $this->page([], PricingProductOverview::class)->assertCountTableRecords(1);
        $this->assertArrayNotHasKey('previous_season_purchase_price', $page->instance()->getFilteredTableQuery()->sole()->getAttributes());
        $this->assertStringNotContainsString('comparison_prior', $page->instance()->getFilteredTableQuery()->toSql());
        $state = $page->instance()->tableColumns;
        foreach ($state as &$column) {
            if ($column['name'] === 'previous_season_purchase_price') {
                $column['isToggled'] = true;
            }
        }
        unset($column);
        $page->call('applyTableColumnManager', $state);
        $record = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertEquals(5, $record->previous_season_purchase_price);
        $this->assertSame('USD', $record->previous_season_purchase_currency);
    }

    public function test_reenabling_a_column_and_exporting_still_loads_its_value_and_source(): void
    {
        $page = $this->page(['previous_season_price'])->sortTable('previous_season_price', 'desc');
        $record = $page->instance()->getTableQueryForExport()->sole();
        $this->assertEquals(9990, $record->previous_season_price);
        $this->assertSame('W26', $record->previous_season_price_season_code);
        $this->assertEquals(1, $record->previous_season_match_count);
        $this->assertArrayNotHasKey('previous_season_purchase_price', $record->getAttributes());
    }

    public function test_active_sort_on_a_hidden_price_remains_correct_without_other_history(): void
    {
        $product = Product::create(['season_id' => $this->row->product->season_id, 'model_code' => 'SECOND', 'name_hu' => 'SECOND27',
            'item_main_group_id' => $this->row->product->item_main_group_id]);
        $offer = ProductPurchasePrice::create(['product_id' => $product->id, 'currency_id' => Currency::where('code', 'USD')->value('id'),
            'supplier_id' => Supplier::sole()->getKey(), 'purchase_price' => 4, 'active' => true]);
        $other = PricingCalculationRow::create(['pricing_project_id' => $this->row->pricing_project_id, 'product_id' => $product->id,
            'price_list_id' => $this->row->price_list_id, 'currency_id' => $this->currency->id, 'price_type' => 'retail',
            'calculated_price' => 10990, 'base_price' => 3000, 'product_purchase_price_id' => $offer->getKey()]);
        $page = $this->page()->sortTable('current_season_purchase_price', 'asc');
        $query = $page->instance()->getTableQueryForExport();
        $this->assertStringNotContainsString('comparison_prior', $query->toSql());
        $records = $query->get();
        $this->assertSame([$other->id, $this->row->id], $records->modelKeys());
        $this->assertEquals([4, 8], $records->pluck('current_season_purchase_price')->all());
    }

    public function test_foreign_retail_page_also_skips_the_hidden_previous_price(): void
    {
        $this->currency->update(['code' => 'EUR']);
        $page = $this->page([], PricingForeignRetailCalculations::class)->assertCountTableRecords(1);
        $record = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertArrayNotHasKey('previous_season_price', $record->getAttributes());
        $this->assertStringNotContainsString('price_list_items', $page->instance()->getFilteredTableQuery()->toSql());
    }
}

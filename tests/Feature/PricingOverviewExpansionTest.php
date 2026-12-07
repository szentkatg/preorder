<?php

namespace Tests\Feature;

use App\Exports\AdminTableExport;
use App\Filament\Pages\PricingProductOverview;
use App\Filament\Pages\PricingWholesaleCalculations;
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
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PricingOverviewExpansionTest extends TestCase
{
    use RefreshDatabase;

    private PricingProject $project;

    private Product $product;

    private Product $prior;

    private array $lists = [];

    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        $current = Season::create(['code' => 'W27', 'name' => 'Tél 27', 'active' => true]);
        $previous = Season::create(['code' => 'W26', 'name' => 'Tél 26', 'active' => false]);
        $group = ItemMainGroup::create(['code' => 'B01', 'name' => 'Táska', 'active' => true]);
        $this->project = PricingProject::create(['season_id' => $current->id, 'name' => 'Téli projekt', 'status' => 'active', 'active' => true]);
        $this->product = Product::create(['season_id' => $current->id, 'model_code' => 'NEW27', 'name_hu' => 'PEAKW27', 'item_main_group_id' => $group->id, 'active' => true]);
        $this->prior = Product::create(['season_id' => $previous->id, 'model_code' => 'OLD26', 'name_hu' => 'PEAK26', 'item_main_group_id' => $group->id, 'active' => true]);
        $this->project->products()->attach($this->product);
        foreach (['HUF', 'CZK', 'PLN', 'EUR'] as $code) {
            $currencies[$code] = Currency::create(['code' => $code, 'name' => $code, 'active' => true]);
        }
        foreach (['rh' => ['Retail_HU', 'retail', 'HUF'], 'rc' => ['Retail_CZ', 'retail', 'CZK'], 'rp' => ['Retail_PL', 'retail', 'PLN'],
            're' => ['Retail_EU', 'retail', 'EUR'], 'wh' => ['Wholesale_HU', 'wholesale', 'HUF'], 'we' => ['Wholesale_EU', 'wholesale', 'EUR'],
            'oh' => ['Outlet_HU', 'outlet', 'HUF'], 'oc' => ['Outlet_CZ', 'outlet', 'CZK'], 'de' => ['Distributor_EUR', 'distributor', 'EUR']] as $key => [$code, $type, $currency]) {
            $this->lists[$key] = PriceList::create(['code' => $code, 'name' => $code, 'type' => $type, 'currency_id' => $currencies[$currency]->id, 'active' => true,
                'source_retail_price_list_id' => $type === 'outlet' ? $this->lists[$currency === 'HUF' ? 'rh' : 'rc']->id : null]);
        }
        $this->rows['cost'] = PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $this->product->id,
            'price_type' => 'cost', 'currency_id' => $currencies['HUF']->id, 'calculated_price' => 1000, 'status' => 'approved']);
        $this->rows['rh'] = $this->price('rh', 4000, ['base_price' => 1000, 'multiplier' => 4]);
        $this->rows['rc'] = $this->price('rc', 299, ['base_price' => 250, 'multiplier' => 1.1, 'source_retail_row_id' => $this->rows['rh']->id, 'retail_exchange_rate' => 16]);
        $this->rows['rp'] = $this->price('rp', 59.99, ['base_price' => 4000 / 84, 'multiplier' => 1.13, 'source_retail_row_id' => $this->rows['rh']->id, 'retail_exchange_rate' => 84]);
        $this->rows['re'] = $this->price('re', 12.95, ['base_price' => 10, 'multiplier' => 1.1, 'source_retail_row_id' => $this->rows['rh']->id, 'retail_exchange_rate' => 400]);
        $this->rows['wh'] = $this->price('wh', 2000, ['base_price' => 4000, 'source_retail_row_id' => $this->rows['rh']->id]);
        $this->rows['we'] = $this->price('we', 6.5, ['base_price' => 12.95, 'source_retail_row_id' => $this->rows['re']->id]);
        $this->rows['oh'] = $this->price('oh', 2790, ['base_price' => 4000, 'outlet_discount_percent' => 30, 'source_retail_row_id' => $this->rows['rh']->id]);
        $this->rows['oc'] = $this->price('oc', 199, ['base_price' => 299, 'outlet_discount_percent' => 30, 'source_retail_row_id' => $this->rows['rc']->id]);
        $this->rows['de'] = $this->price('de', 5.85, ['source_retail_row_id' => $this->rows['re']->id, 'source_wholesale_row_id' => $this->rows['we']->id, 'distributor_discount_percent' => 10]);
        foreach (['rh' => 2990, 'rc' => 249, 'rp' => 54.99, 're' => 11.95, 'wh' => 1790, 'we' => 5.95, 'oh' => 1990, 'oc' => 149, 'de' => 4.95] as $key => $price) {
            PriceListItem::create(['season_id' => $previous->id, 'product_id' => $this->prior->id, 'price_list_id' => $this->lists[$key]->id, 'net_price' => $price]);
        }
    }

    private function price(string $key, float $price, array $extra = []): PricingCalculationRow
    {
        $list = $this->lists[$key];

        return PricingCalculationRow::create($extra + ['pricing_project_id' => $this->project->id, 'product_id' => $this->product->id,
            'price_list_id' => $list->id, 'price_type' => $list->type, 'currency_id' => $list->currency_id, 'calculated_price' => $price, 'status' => 'approved']);
    }

    private function field(string $key, string $suffix): string
    {
        return 'overview_'.$this->lists[$key]->id.'_'.$suffix;
    }

    public function test_overview_has_published_previous_prices_for_every_type_and_currency(): void
    {
        $page = Livewire::test(PricingProductOverview::class);
        $record = $page->instance()->getFilteredTableQuery()->sole();
        foreach (['rh' => 2990, 'rc' => 249, 'rp' => 54.99, 're' => 11.95, 'wh' => 1790, 'we' => 5.95, 'oh' => 1990, 'oc' => 149, 'de' => 4.95] as $key => $price) {
            $field = $this->field($key, 'previous_price');
            $page->assertTableColumnExists($field);
            $this->assertEquals($price, $record->{$field});
        }
        $page->assertTableColumnExists('pricingProject.name')->assertTableColumnExists('pricingProject.season.code');
    }

    public function test_effective_country_multipliers_use_final_manual_and_retained_prices(): void
    {
        $this->rows['rc']->update(['manual_price' => 349]);
        $this->rows['rp']->update(['retained_price' => 69.99]);
        $page = Livewire::test(PricingProductOverview::class);
        $row = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertEqualsWithDelta(349 / 250, $row->{$this->field('rc', 'country_multiplier')}, .000001);
        $column = $page->instance()->getTable()->getColumn($this->field('rc', 'country_multiplier'))->record($row);
        $this->assertSame('1,396', $column->formatState($column->getState()));
        $this->assertEqualsWithDelta(69.99 / (float) $this->rows['rp']->fresh()->getRawOriginal('base_price'), $row->{$this->field('rp', 'country_multiplier')}, .000001);
        $this->assertNull($page->instance()->getTable()->getColumn($this->field('rh', 'country_multiplier')));
        $page->searchTableColumns([$this->field('rc', 'country_multiplier') => '1,396'])->assertCountTableRecords(1);
    }

    public function test_both_outlet_discounts_are_percentages_of_final_same_currency_retail_price(): void
    {
        $this->rows['oc']->update(['manual_price' => 189]);
        $page = Livewire::test(PricingProductOverview::class);
        $row = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertEqualsWithDelta(30.25, $row->{$this->field('oh', 'outlet_discount')}, .000001);
        $this->assertEqualsWithDelta((1 - 189 / 299) * 100, $row->{$this->field('oc', 'outlet_discount')}, .000001);
        foreach (['oh', 'oc'] as $key) {
            $this->assertNull($page->instance()->getTable()->getColumn($this->field($key, 'retail_ratio')));
            $column = $page->instance()->getTable()->getColumn($this->field($key, 'outlet_discount'))->record($row);
            $this->assertStringContainsString('Végleges outlet kedvezmény', $column->getLabel());
            $this->assertStringContainsString('%', $column->formatState($column->getState()));
        }
        $this->rows['rc']->update(['manual_price' => 0]);
        $row = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertNull($row->{$this->field('oc', 'outlet_discount')});
    }

    public function test_missing_outlet_calculation_keeps_configured_czk_columns_without_creating_data(): void
    {
        $this->rows['oc']->delete();
        $before = PricingCalculationRow::count();
        $page = Livewire::test(PricingProductOverview::class)->assertTableColumnExists($this->field('oc', 'price'));
        $row = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertNull($row->{$this->field('oc', 'price')});
        $this->assertNull($row->{$this->field('oc', 'outlet_discount')});
        $this->assertEquals(149, $row->{$this->field('oc', 'previous_price')});
        $this->assertSame($before, PricingCalculationRow::count());
    }

    private function secondProject(): array
    {
        $season = Season::create(['code' => 'S27', 'name' => 'Nyár 27']);
        $previous = Season::create(['code' => 'S26', 'name' => 'Nyár 26']);
        $project = PricingProject::create(['season_id' => $season->id, 'name' => 'Nyári projekt', 'status' => 'active', 'active' => true]);
        $product = Product::create(['season_id' => $season->id, 'item_main_group_id' => $this->product->item_main_group_id, 'model_code' => 'SUMMER27', 'name_hu' => 'SUN27', 'active' => true]);
        $prior = Product::create(['season_id' => $previous->id, 'item_main_group_id' => $product->item_main_group_id, 'model_code' => 'SUMMER26', 'name_hu' => 'SUNS26', 'active' => true]);
        $project->products()->attach($product);
        $cost = PricingCalculationRow::create(['pricing_project_id' => $project->id, 'product_id' => $product->id, 'price_type' => 'cost', 'currency_id' => $this->lists['rh']->currency_id, 'calculated_price' => 2000]);
        PricingCalculationRow::create(['pricing_project_id' => $project->id, 'product_id' => $product->id, 'price_list_id' => $this->lists['rh']->id,
            'price_type' => 'retail', 'currency_id' => $cost->currency_id, 'calculated_price' => 6990]);
        PriceListItem::create(['season_id' => $previous->id, 'product_id' => $prior->id, 'price_list_id' => $this->lists['rh']->id, 'net_price' => 5990]);

        return [$project, $cost, $prior];
    }

    public function test_multiple_projects_use_each_own_season_and_persist_without_loading_unselected_projects(): void
    {
        [$second, $cost, $prior] = $this->secondProject();
        $page = Livewire::test(PricingProductOverview::class)->assertCountTableRecords(0)
            ->call('selectPricingProjects', [$this->project->id, $second->id])->assertCountTableRecords(2);
        $rows = $page->instance()->getFilteredTableQuery()->get()->keyBy('pricing_project_id');
        $field = $this->field('rh', 'previous_price');
        $this->assertEquals(2990, $rows[$this->project->id]->{$field});
        $this->assertEquals(5990, $rows[$second->id]->{$field});
        Livewire::test(PricingProductOverview::class)->assertCountTableRecords(2);
        $page->sortTable($field, 'desc');
        $this->assertSame($second->id, $page->instance()->getFilteredSortedTableQuery()->first()->pricing_project_id);
        $page->searchTableColumns([$field => '5990'])->assertCountTableRecords(1);
        $page->call('selectPricingProjects', [$second->id])->assertCountTableRecords(1)->assertCanNotSeeTableRecords([$this->rows['cost']]);
        $page->call('selectPricingProjects', [])->assertCountTableRecords(0);
    }

    public function test_multiple_seasons_also_use_their_own_previous_purchase_prices_and_filters(): void
    {
        [$second, $cost, $prior] = $this->secondProject();
        $supplier = Supplier::create(['erp_partner_code' => 'SUP', 'name' => 'Beszállító']);
        foreach ([$this->prior->id => 25, $prior->id => 75] as $product => $price) {
            ProductPurchasePrice::create(['product_id' => $product, 'supplier_id' => $supplier->getKey(), 'currency_id' => $cost->currency_id, 'purchase_price' => $price, 'active' => true]);
        }
        $page = Livewire::test(PricingProductOverview::class)->call('selectPricingProjects', [$this->project->id, $second->id]);
        $rows = $page->instance()->getFilteredTableQuery()->get()->keyBy('pricing_project_id');
        $this->assertEquals(25, $rows[$this->project->id]->previous_season_purchase_price);
        $this->assertEquals(75, $rows[$second->id]->previous_season_purchase_price);
        $page->searchTableColumns(['previous_season_purchase_price' => '75'])->assertCountTableRecords(1);
    }

    public function test_history_and_outlet_discounts_export_as_numbers_with_saved_decimal_preferences(): void
    {
        $page = Livewire::test(PricingProductOverview::class);
        $history = $this->field('wh', 'previous_price');
        $discount = $this->field('oc', 'outlet_discount');
        $country = $this->field('rc', 'country_multiplier');
        $page->call('savePricingDecimalPlaces', [$history => 0, $discount => 2, $country => 3])->assertHasNoErrors();
        $columns = array_map(fn ($name) => $page->instance()->getTable()->getColumn($name), [$history, $discount, $country]);
        $query = $page->instance()->getTableQueryForExport();
        $export = new AdminTableExport($query, $columns, $page->instance()->pricingDecimalExportFormats($columns));
        $values = $export->map($query->sole());
        $this->assertEquals(1790, $values[0]);
        $this->assertIsFloat($values[1]);
        $this->assertEqualsWithDelta((1 - 199 / 299) * 100, $values[1], .000001);
        $this->assertEqualsWithDelta(299 / 250, $values[2], .000001);
        $this->assertSame(['A' => '#,##0', 'B' => '#,##0.00', 'C' => '#,##0.000'], $export->columnFormats());
    }

    public function test_wholesale_huf_and_eur_show_only_their_own_historical_list_price(): void
    {
        $page = Livewire::test(PricingWholesaleCalculations::class)->assertTableColumnExists('previous_season_price');
        $this->assertEquals(1790, $page->instance()->getFilteredTableQuery()->sole()->previous_season_price);
        $page->call('selectWholesaleCurrency', 'EUR')->assertTableColumnExists('previous_season_price');
        $this->assertEquals(5.95, $page->instance()->getFilteredTableQuery()->sole()->previous_season_price);
        $page->searchTableColumns(['previous_season_price' => '5,95'])->assertCountTableRecords(1);
        $column = $page->instance()->getTable()->getColumn('previous_season_price');
        $export = new AdminTableExport($page->instance()->getTableQueryForExport(), [$column]);
        $this->assertEquals(5.95, $export->map($page->instance()->getTableQueryForExport()->sole())[0]);
    }

    public function test_closed_projects_require_archive_and_cannot_be_edited(): void
    {
        [$closed, $cost] = $this->secondProject();
        $closed->update(['status' => 'closed']);
        Livewire::test(PricingProductOverview::class)->call('selectPricingProjects', [$closed->id])->assertStatus(422);
        $page = Livewire::test(PricingProductOverview::class)->call('setPricingArchive', true)->assertCountTableRecords(1);
        $this->assertFalse($page->instance()->pricingWorkspaceIsEditable());
        $this->assertFalse($page->instance()->canEditProductPricing($cost));
    }

    public function test_multiple_project_selector_applies_changes_from_the_real_form_field(): void
    {
        [$second] = $this->secondProject();
        $page = Livewire::test(PricingProductOverview::class)->assertSeeHtml('data-overview-project-selector')
            ->set('overviewProjectSelection', [(string) $this->project->id, (string) $second->id])->assertCountTableRecords(2);
        $this->assertEqualsCanonicalizing([$this->project->id, $second->id], $page->get('overviewProjectIds'));
        $page->set('overviewProjectSelection', [])->assertCountTableRecords(0);
    }

    public function test_selected_projects_are_locked_and_invalid_ids_are_rejected(): void
    {
        Livewire::test(PricingProductOverview::class)->call('selectPricingProjects', [999999])->assertStatus(422);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(PricingProductOverview::class)->set('overviewProjectIds', [999999]);
    }

    public function test_previous_wholesale_price_falls_back_but_never_overrides_an_explicit_pair(): void
    {
        PriceListItem::where('price_list_id', $this->lists['wh']->id)->delete();
        $olderSeason = Season::create(['code' => 'W25', 'name' => 'Tél 25']);
        $older = Product::create(['season_id' => $olderSeason->id, 'model_code' => 'OLD25', 'name_hu' => 'PEAK25', 'item_main_group_id' => $this->product->item_main_group_id]);
        PriceListItem::create(['season_id' => $olderSeason->id, 'product_id' => $older->id, 'price_list_id' => $this->lists['wh']->id, 'net_price' => 1490]);
        $page = Livewire::test(PricingProductOverview::class);
        $this->assertEquals(1490, $page->instance()->getFilteredTableQuery()->sole()->{$this->field('wh', 'previous_price')});
        $wholesale = Livewire::test(PricingWholesaleCalculations::class);
        $this->assertEquals(1490, $wholesale->instance()->getFilteredTableQuery()->sole()->previous_season_price);
        $this->product->update(['previous_season_match_override' => true, 'previous_season_product_id' => $this->prior->id]);
        $this->assertNull($page->instance()->getFilteredTableQuery()->sole()->{$this->field('wh', 'previous_price')});
        $this->assertNull($wholesale->instance()->getFilteredTableQuery()->sole()->previous_season_price);
    }

    public function test_hidden_history_columns_do_not_execute_published_price_lookups(): void
    {
        $page = Livewire::test(PricingProductOverview::class);
        $state = $page->get('tableColumns');
        foreach ($state as &$column) {
            if (str_ends_with($column['name'], '_previous_price') || str_starts_with($column['name'], 'previous_season_purchase_')) {
                $column['isToggled'] = false;
            }
        }
        unset($column);
        $page->call('applyTableColumnManager', $state);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $row = $page->instance()->getFilteredTableQuery()->sole();
            $this->assertArrayNotHasKey($this->field('wh', 'previous_price'), $row->getAttributes());
            $this->assertStringNotContainsString('price_list_items', implode(' ', array_column(DB::getQueryLog(), 'query')));
        } finally {
            DB::disableQueryLog();
        }
        $page->searchTableColumns([$this->field('wh', 'previous_price') => '1790'])->assertCountTableRecords(1);
        $this->assertEquals(1790, $page->instance()->getFilteredTableQuery()->sole()->{$this->field('wh', 'previous_price')});
    }

    public function test_outlet_discount_can_be_negative_and_does_not_use_a_different_currency_source(): void
    {
        $this->rows['oc']->update(['manual_price' => 350]);
        $page = Livewire::test(PricingProductOverview::class);
        $row = $page->instance()->getFilteredTableQuery()->sole();
        $this->assertEqualsWithDelta((1 - 350 / 299) * 100, $row->{$this->field('oc', 'outlet_discount')}, .000001);
        $this->rows['oc']->update(['source_retail_row_id' => $this->rows['rh']->id]);
        $this->assertNull($page->instance()->getFilteredTableQuery()->sole()->{$this->field('oc', 'outlet_discount')});
    }
}

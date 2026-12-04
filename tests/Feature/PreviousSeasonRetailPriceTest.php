<?php

namespace Tests\Feature;

use App\Exports\AdminTableExport;
use App\Filament\Pages\PricingForeignRetailCalculations;
use App\Filament\Pages\PricingHufRetailCalculations;
use App\Filament\Pages\PricingProductOverview;
use App\Models\Brand;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ExchangeRate;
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
use App\Services\Pricing\PreviousSeasonRetailPriceService;
use App\Services\Pricing\RetailSeasonPurchasePriceComparison;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PreviousSeasonRetailPriceTest extends TestCase
{
    use RefreshDatabase;

    private Season $current;

    private Season $previous;

    private PricingProject $project;

    private PriceList $list;

    private Product $product;

    private Product $pair;

    private PricingCalculationRow $row;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $this->current = Season::create(['code' => 'W27', 'name' => 'Tél 27', 'active' => true]);
        $this->previous = Season::create(['code' => 'W26', 'name' => 'Tél 26', 'active' => false]);
        ItemMainGroup::create(['code' => 'TEST', 'name' => 'Teszt', 'active' => true]);
        $huf = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $this->list = PriceList::create(['code' => 'HU', 'name' => 'Kisker', 'type' => 'retail', 'currency_id' => $huf->id, 'active' => true]);
        $this->project = PricingProject::create(['name' => 'Tél', 'season_id' => $this->current->id, 'status' => 'active', 'active' => true]);
        $this->product = $this->product($this->current, 'NACKW27', 'NEW');
        $this->pair = $this->product($this->previous, 'NACKW26', 'OLD');
        PriceListItem::create(['price_list_id' => $this->list->id, 'season_id' => $this->previous->id,
            'product_id' => $this->pair->id, 'net_price' => 9990]);
        $this->row = PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $this->product->id,
            'currency_id' => $huf->id, 'price_type' => 'retail', 'price_list_id' => $this->list->id, 'calculated_price' => 12990]);
    }

    public function test_previous_season_uses_the_same_season_type_not_the_previous_database_id(): void
    {
        $service = app(PreviousSeasonRetailPriceService::class);
        Season::create(['code' => 'S26', 'name' => 'Nyár 26']);
        $summer = Season::create(['code' => 'S27', 'name' => 'Nyár 27']);
        $this->assertSame('W26', $service->previousSeason($this->current)->code);
        $this->assertSame('S26', $service->previousSeason($summer)->code);
        $this->assertNull($service->previousSeason(Season::create(['code' => 'CUSTOM', 'name' => 'Egyedi'])));
    }

    public function test_matching_uses_hungarian_name_and_shows_price_list_item_not_calculation_price(): void
    {
        $row = $this->query()->firstOrFail();
        $this->assertEquals(9990, $row->previous_season_price);
        $this->assertEquals($this->pair->id, $row->matched_previous_product_id);
        $this->assertNotEquals($this->product->model_code, $this->pair->model_code);
        $oldProject = PricingProject::create(['season_id' => $this->previous->id, 'name' => 'Régi', 'status' => 'closed']);
        PricingCalculationRow::create(['pricing_project_id' => $oldProject->id, 'product_id' => $this->pair->id, 'price_type' => 'retail',
            'currency_id' => $this->list->currency_id, 'price_list_id' => $this->list->id, 'calculated_price' => 5555]);
        $this->assertEquals(9990, $this->query()->firstOrFail()->previous_season_price);
    }

    public function test_first_season_name_without_a_suffix_can_match_a_later_suffixed_name(): void
    {
        $this->pair->update(['name_hu' => 'NACK']);
        $this->assertEquals(9990, $this->query()->firstOrFail()->previous_season_price);
        $this->product->update(['name_hu' => 'NACK']);
        $this->assertEquals(9990, $this->query()->firstOrFail()->previous_season_price);
    }

    public static function mixedSeasonSuffixes(): array
    {
        return [
            ['PEAKW27', 'PEAK26'], ['PEAK27', 'PEAKW26'], ['PEAK27', 'PEAK26'],
            [' PEAK27 ', 'peak26'], ['TÁSKA27', 'TÁSKAW26'], ['PEAK', 'PEAK26'], ['PEAK27', 'PEAK'], ['PEAKS27', 'PEAKSW26'],
        ];
    }

    #[DataProvider('mixedSeasonSuffixes')]
    public function test_full_season_and_year_only_suffixes_can_be_mixed(string $current, string $previous): void
    {
        $this->product->update(['name_hu' => $current]);
        $this->pair->update(['name_hu' => $previous]);
        $shown = $this->query()->sole();
        $this->assertEquals(9990, $shown->previous_season_price);
        $this->assertSame('W26', $shown->previous_season_price_season_code);
        $this->assertEquals($this->pair->id, $shown->matched_previous_product_id);
    }

    public function test_other_season_type_and_empty_base_names_are_not_falsely_matched(): void
    {
        $this->product->update(['name_hu' => 'PEAKS27']);
        $this->pair->update(['name_hu' => 'PEAK26']);
        $this->assertNull($this->query()->sole()->previous_season_price);
        $this->product->update(['name_hu' => '27']);
        $this->pair->update(['name_hu' => '26']);
        $this->assertNull($this->query()->sole()->previous_season_price);
    }

    private function olderPair(string $name = 'NACK25'): Product
    {
        $season = Season::firstOrCreate(['code' => 'W25'], ['name' => 'Tél 25']);
        $product = $this->product($season, $name, 'OLDER'.Product::count());
        PriceListItem::create(['price_list_id' => $this->list->id, 'season_id' => $season->id, 'product_id' => $product->id, 'net_price' => 7990]);

        return $product;
    }

    public function test_older_season_price_is_used_only_when_the_previous_list_has_no_price(): void
    {
        $older = $this->olderPair();
        $this->assertEquals(9990, $this->query()->sole()->previous_season_price);
        PriceListItem::where('season_id', $this->previous->id)->delete();
        $shown = $this->query()->sole();
        $this->assertEquals(7990, $shown->previous_season_price);
        $this->assertSame('W25', $shown->previous_season_price_season_code);
        // The direct previous-season pair used by purchase-price comparisons
        // is not silently replaced by the retail-price fallback.
        $this->assertEquals($this->pair->id, $shown->matched_previous_product_id);
        $this->offer($this->pair, 5, 'USD');
        $this->offer($older, 1, 'USD');
        $this->assertEquals(5, $this->purchaseComparison()->previous_season_purchase_price);
    }

    public function test_no_immediate_pair_or_even_missing_previous_season_can_fall_back(): void
    {
        $this->olderPair();
        $this->pair->update(['name_hu' => 'OTHER26']);
        $this->assertEquals(7990, $this->query()->sole()->previous_season_price);
        $this->previous->update(['code' => 'CUSTOM26']);
        $shown = $this->query()->sole();
        $this->assertEquals(7990, $shown->previous_season_price);
        $this->assertSame('W25', $shown->previous_season_price_season_code);
    }

    public function test_ambiguity_in_either_historical_season_is_not_hidden_by_fallback(): void
    {
        $older = $this->olderPair();
        $duplicate = $this->product($this->previous, 'NACK26', 'DUP26');
        $this->assertNull($this->query()->sole()->previous_season_price);
        $duplicate->delete();
        PriceListItem::where('season_id', $this->previous->id)->delete();
        $this->product($older->season, 'NACKW25', 'DUP25');
        $shown = $this->query()->sole();
        $this->assertNull($shown->previous_season_price);
        $this->assertNull($shown->previous_season_price_season_code);
        $this->assertEquals(2, $shown->previous_season_fallback_match_count);
    }

    public function test_manual_pair_and_explicit_none_are_never_overridden_by_an_older_price(): void
    {
        $this->olderPair();
        PriceListItem::where('season_id', $this->previous->id)->delete();
        $service = app(PreviousSeasonRetailPriceService::class);
        $service->setPair($this->project, $this->product, 'manual', $this->pair->id);
        $this->assertNull($this->query()->sole()->previous_season_price);
        $service->setPair($this->project, $this->product, 'none', null);
        $this->assertNull($this->query()->sole()->previous_season_price);
        $service->setPair($this->project, $this->product, 'auto', null);
        $this->assertEquals(7990, $this->query()->sole()->previous_season_price);
    }

    public function test_zero_price_is_a_real_price_and_fallback_stays_in_the_same_list_and_season_type(): void
    {
        $this->olderPair();
        PriceListItem::where('season_id', $this->previous->id)->update(['net_price' => 0]);
        $shown = $this->query()->sole();
        $this->assertEquals(0, $shown->previous_season_price);
        $this->assertSame('W26', $shown->previous_season_price_season_code);
        PriceListItem::where('season_id', $this->previous->id)->delete();
        PriceListItem::where('season_id', Season::where('code', 'W25')->value('id'))->update(['season_id' => $this->previous->id]);
        $this->assertNull($this->query()->sole()->previous_season_price);
    }

    public function test_fallback_does_not_use_another_brand_list_or_third_older_season(): void
    {
        $older = $this->olderPair();
        PriceListItem::where('season_id', $this->previous->id)->delete();
        $otherList = PriceList::create(['code' => 'OTHER', 'name' => 'Másik', 'type' => 'retail', 'currency_id' => $this->list->currency_id]);
        $item = PriceListItem::where('product_id', $older->id)->sole();
        $item->update(['price_list_id' => $otherList->id]);
        $this->assertNull($this->query()->sole()->previous_season_price);
        $item->update(['price_list_id' => $this->list->id]);
        $older->update(['brand_id' => Brand::create(['code' => 'OTHER', 'name' => 'Másik'])->id]);
        $this->assertNull($this->query()->sole()->previous_season_price);
        $older->update(['brand_id' => null]);
        $this->assertEquals(7990, $this->query()->sole()->previous_season_price);
        $older->season->update(['code' => 'W24']);
        $this->assertNull($this->query()->sole()->previous_season_price);
    }

    public function test_summer_seasons_also_support_year_only_and_two_year_lookback(): void
    {
        $this->current->update(['code' => 'S27']);
        $this->previous->update(['code' => 'S26']);
        $this->product->update(['name_hu' => 'PEAK27']);
        $this->pair->update(['name_hu' => 'PEAKS26']);
        $this->assertEquals(9990, $this->query()->sole()->previous_season_price);
        $season = Season::create(['code' => 'S25', 'name' => 'Nyár 25']);
        $older = $this->product($season, 'PEAK25', 'SUMMER_OLD');
        PriceListItem::create(['price_list_id' => $this->list->id, 'season_id' => $season->id, 'product_id' => $older->id, 'net_price' => 6590]);
        PriceListItem::where('season_id', $this->previous->id)->delete();
        $shown = $this->query()->sole();
        $this->assertEquals(6590, $shown->previous_season_price);
        $this->assertSame('S25', $shown->previous_season_price_season_code);
    }

    public function test_fallback_price_can_be_filtered_sorted_and_identified_in_the_tooltip(): void
    {
        $this->olderPair();
        PriceListItem::where('season_id', $this->previous->id)->delete();
        $page = Livewire::test(PricingHufRetailCalculations::class)
            ->sortTable('previous_season_price')->searchTableColumns(['previous_season_price' => '7990'])
            ->assertCanSeeTableRecords([$this->row]);
        $shown = $page->instance()->getFilteredTableQuery()->whereKey($this->row->id)->sole();
        $this->assertSame('W25', $shown->previous_season_price_season_code);
        $tooltip = $page->instance()->getTable()->getColumn('previous_season_price')->record($shown)->getTooltip();
        $this->assertStringContainsString('W25', $tooltip);
    }

    public function test_accented_names_and_whitespace_are_matched_without_truncating_extra_characters(): void
    {
        $this->product->update(['name_hu' => '  TÁSKAW27  ']);
        $this->pair->update(['name_hu' => 'TÁSKAW26']);
        $this->assertEquals(9990, $this->query()->firstOrFail()->previous_season_price);
        $this->product->update(['name_hu' => 'W27']);
        $this->pair->update(['name_hu' => 'W26']);
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
    }

    public function test_only_the_matching_season_suffix_is_removed(): void
    {
        $this->pair->update(['name_hu' => 'NACKW25']);
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
        $this->product->update(['name_hu' => 'NACKW25']);
        $this->assertEquals(9990, $this->query()->firstOrFail()->previous_season_price);
    }

    public function test_ambiguous_matches_and_missing_price_items_return_null_not_an_arbitrary_price(): void
    {
        $duplicate = $this->product($this->previous, 'NACK', 'DUP');
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
        $this->assertNull($this->query()->firstOrFail()->matched_previous_product_id);
        $this->assertEquals(2, $this->query()->firstOrFail()->previous_season_match_count);
        $duplicate->delete();
        PriceListItem::query()->delete();
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
        $this->assertEquals($this->pair->id, $this->query()->firstOrFail()->matched_previous_product_id);
    }

    public function test_price_from_another_list_or_a_wrong_season_is_never_used(): void
    {
        PriceListItem::query()->delete();
        $other = PriceList::create(['code' => 'OTHER', 'name' => 'Másik', 'type' => 'retail', 'currency_id' => $this->list->currency_id, 'active' => true]);
        PriceListItem::create(['price_list_id' => $other->id, 'season_id' => $this->previous->id, 'product_id' => $this->pair->id, 'net_price' => 3333]);
        PriceListItem::create(['price_list_id' => $this->list->id, 'season_id' => $this->current->id, 'product_id' => $this->pair->id, 'net_price' => 4444]);
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
    }

    public function test_manual_pair_none_and_restored_automatic_mode_persist_for_all_retail_lists(): void
    {
        $alternative = $this->product($this->previous, 'OTHERW26', 'OTHER');
        PriceListItem::create(['price_list_id' => $this->list->id, 'season_id' => $this->previous->id, 'product_id' => $alternative->id, 'net_price' => 1111]);
        $service = app(PreviousSeasonRetailPriceService::class);
        $service->setPair($this->project, $this->product, 'manual', $alternative->id);
        $this->assertTrue((bool) $this->product->fresh()->previous_season_match_override);
        $this->assertEquals(1111, $this->query()->firstOrFail()->previous_season_price);
        $service->setPair($this->project, $this->product, 'none', null);
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
        $service->setPair($this->project, $this->product, 'auto', null);
        $this->assertFalse((bool) $this->product->fresh()->previous_season_match_override);
        $this->assertEquals(9990, $this->query()->firstOrFail()->previous_season_price);
    }

    public function test_manual_pair_outside_previous_season_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        app(PreviousSeasonRetailPriceService::class)->setPair($this->project, $this->product, 'manual', $this->product->id);
    }

    public function test_read_only_users_cannot_change_pairs(): void
    {
        $this->actingAs(User::factory()->create());
        $this->expectException(AuthorizationException::class);
        app(PreviousSeasonRetailPriceService::class)->setPair($this->project, $this->product, 'none', null);
    }

    public function test_closed_project_cannot_change_a_pair_even_using_a_stale_open_project(): void
    {
        $stale = $this->project->fresh();
        $this->project->update(['status' => 'closed']);
        $this->expectException(DomainException::class);
        app(PreviousSeasonRetailPriceService::class)->setPair($stale, $this->product, 'none', null);
    }

    public function test_previous_price_column_is_sortable_searchable_and_numeric_in_excel(): void
    {
        $page = Livewire::test(PricingHufRetailCalculations::class)->assertSee('Előző szezon kisker HUF')
            ->sortTable('previous_season_price')->assertCanSeeTableRecords([$this->row])
            ->searchTableColumns(['previous_season_price' => '9990'])->assertCanSeeTableRecords([$this->row]);
        $column = $page->instance()->getTable()->getColumn('previous_season_price');
        $export = new AdminTableExport($page->instance()->getTableQueryForExport(), [$column]);
        $this->assertEquals([9990], $export->map($this->query()->firstOrFail()));
        $file = tempnam(sys_get_temp_dir(), 'previous-retail-');
        $previousBinder = Cell::getValueBinder();
        try {
            file_put_contents($file, \Maatwebsite\Excel\Facades\Excel::raw($export, Excel::XLSX));
            Cell::setValueBinder(new DefaultValueBinder);
            $sheet = IOFactory::load($file)->getActiveSheet();
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A2')->getDataType());
            $this->assertEquals(9990, $sheet->getCell('A2')->getValue());
        } finally {
            Cell::setValueBinder($previousBinder);
            @unlink($file);
        }
        $page->searchTableColumns(['previous_season_price' => '123'])->assertCanNotSeeTableRecords([$this->row]);
    }

    public function test_pairing_action_is_available_on_the_retail_workspace(): void
    {
        Livewire::test(PricingHufRetailCalculations::class)->callAction('pairPreviousSeasonProduct', ['mode' => 'none'], ['record_id' => $this->row->id])
            ->assertHasNoErrors();
        $this->assertTrue((bool) $this->product->fresh()->previous_season_match_override);
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
    }

    public function test_same_name_from_another_brand_does_not_override_the_same_brand_pair(): void
    {
        $brand = Brand::create(['code' => 'OTHER', 'name' => 'Másik', 'active' => true]);
        $other = $this->product($this->previous, 'NACKW26', 'OTHERBRAND');
        $other->update(['brand_id' => $brand->id]);
        $this->assertEquals($this->pair->id, $this->query()->firstOrFail()->matched_previous_product_id);
        $this->pair->update(['brand_id' => $brand->id]);
        $this->assertNull($this->query()->firstOrFail()->matched_previous_product_id);
    }

    public function test_manual_pair_is_shared_with_other_currency_prices_but_each_list_has_its_own_price(): void
    {
        $eur = Currency::create(['code' => 'EUR', 'name' => 'Euro', 'active' => true]);
        $list = PriceList::create(['code' => 'EUR', 'name' => 'Euro kisker', 'type' => 'retail', 'currency_id' => $eur->id, 'active' => true]);
        $alternative = $this->product($this->previous, 'OTHERW26', 'MANUAL');
        app(PreviousSeasonRetailPriceService::class)->setPair($this->project, $this->product, 'manual', $alternative->id);
        PriceListItem::create(['price_list_id' => $list->id, 'season_id' => $this->previous->id, 'product_id' => $alternative->id, 'net_price' => 24.95]);
        $row = PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $this->product->id,
            'price_list_id' => $list->id, 'currency_id' => $eur->id, 'price_type' => 'retail', 'calculated_price' => 29.95]);
        $selected = app(PreviousSeasonRetailPriceService::class)->addColumns(PricingCalculationRow::whereKey($row->id), $this->current->id)->firstOrFail();
        $this->assertEquals(24.95, $selected->previous_season_price);
        $this->assertEquals($alternative->id, $selected->matched_previous_product_id);
        $this->assertNull($this->query()->firstOrFail()->previous_season_price);
    }

    private function query(): Builder
    {
        return app(PreviousSeasonRetailPriceService::class)->addColumns(PricingCalculationRow::whereKey($this->row->id), $this->current->id);
    }

    public function test_four_hundred_models_are_matched_in_one_sql_query_not_with_per_row_lookups(): void
    {
        for ($index = 1; $index < 400; $index++) {
            $current = $this->product($this->current, 'MODEL'.$index.'W27', 'NEW'.$index);
            $previous = $this->product($this->previous, 'MODEL'.$index.'W26', 'OLD'.$index);
            PriceListItem::create(['price_list_id' => $this->list->id, 'season_id' => $this->previous->id, 'product_id' => $previous->id, 'net_price' => 1000 + $index]);
            PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $current->id,
                'currency_id' => $this->list->currency_id, 'price_type' => 'retail', 'price_list_id' => $this->list->id, 'calculated_price' => 2000 + $index]);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $records = app(PreviousSeasonRetailPriceService::class)->addColumns(
                PricingCalculationRow::where('pricing_project_id', $this->project->id), $this->current->id,
            )->get();
            $this->assertCount(400, $records);
            $this->assertCount(400, $records->filter(fn ($record): bool => $record->previous_season_price !== null));
            $this->assertLessThanOrEqual(12, count(DB::getQueryLog()));
            if (getenv('PREORDER_PRICE_QUERY_BENCHMARK')) {
                fwrite(STDERR, json_encode(['historical_price_models' => $records->count(),
                    'queries' => count(DB::getQueryLog()), 'query_ms' => array_sum(array_column(DB::getQueryLog(), 'time'))]).PHP_EOL);
            }
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_four_hundred_fallbacks_also_use_a_constant_number_of_queries(): void
    {
        $older = $this->olderPair()->season;
        PriceListItem::where('season_id', $this->previous->id)->delete();
        for ($index = 1; $index < 400; $index++) {
            $current = $this->product($this->current, 'MODEL'.$index.'27', 'NEW'.$index);
            $this->product($this->previous, 'MODEL'.$index.'W26', 'OLD'.$index);
            $prior = $this->product($older, 'MODEL'.$index.'25', 'OLDER_'.$index);
            PriceListItem::create(['price_list_id' => $this->list->id, 'season_id' => $older->id, 'product_id' => $prior->id, 'net_price' => 1000 + $index]);
            PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $current->id,
                'currency_id' => $this->list->currency_id, 'price_type' => 'retail', 'price_list_id' => $this->list->id]);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $records = app(PreviousSeasonRetailPriceService::class)->addColumns(
                PricingCalculationRow::where('pricing_project_id', $this->project->id), $this->current->id)->get();
            $this->assertCount(400, $records);
            $this->assertCount(400, $records->where('previous_season_price_season_code', 'W25'));
            $this->assertLessThanOrEqual(3, count(DB::getQueryLog()));
            if (getenv('PREORDER_PRICE_QUERY_BENCHMARK')) {
                fwrite(STDERR, json_encode(['historical_price_models' => $records->count(), 'fallback' => true,
                    'queries' => count(DB::getQueryLog()), 'query_ms' => array_sum(array_column(DB::getQueryLog(), 'time'))]).PHP_EOL);
            }
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_season_purchase_comparison_uses_master_prices_and_prior_season_fx_not_raw_or_current_fx(): void
    {
        $usd = $this->offer($this->pair, 10, 'USD');
        $eur = $this->offer($this->pair, 9, 'EUR');
        $this->offer($this->pair, .1, 'USD', active: false);
        $current = $this->offer($this->product, 8.8, 'USD');
        $this->row->update(['product_purchase_price_id' => $current->getKey(), 'purchase_currency_id' => $current->currency_id,
            'supplier_id' => $current->supplier_id, 'purchase_price' => 8]);
        foreach ([[$usd->currency_id, 380, 1000], [$eur->currency_id, 450, 100]] as [$currency, $previousRate, $currentRate]) {
            ExchangeRate::create(['season_id' => $this->previous->id, 'currency_id' => $currency, 'rate_to_huf' => $previousRate, 'active' => true]);
            ExchangeRate::create(['season_id' => $this->current->id, 'currency_id' => $currency, 'rate_to_huf' => $currentRate, 'active' => true]);
        }
        $shown = $this->purchaseComparison();
        $this->assertEquals(10, $shown->previous_season_purchase_price); // USD 3800 HUF beats EUR 4050 HUF.
        $this->assertSame('USD', $shown->previous_season_purchase_currency);
        $this->assertEquals(8.8, $shown->current_season_purchase_price);
        $current->update(['purchase_price' => 9.1234, 'currency_id' => $eur->currency_id]);
        $shown = $this->purchaseComparison();
        $this->assertEquals(9.1234, $shown->current_season_purchase_price);
        $this->assertSame('EUR', $shown->current_season_purchase_currency);
        $this->assertSame('8.0000', $this->row->fresh()->purchase_price); // Snapshot is not rewritten.
        $this->offer($this->pair, 3600, 'HUF');
        $this->assertEquals(3600, $this->purchaseComparison()->previous_season_purchase_price);
        $this->assertSame('HUF', $this->purchaseComparison()->previous_season_purchase_currency);
    }

    public function test_previous_purchase_obeys_manual_pairs_none_and_ambiguous_automatic_pairs(): void
    {
        $this->offer($this->pair, 5, 'USD');
        $duplicate = $this->product($this->previous, 'NACK', 'DUP');
        $this->offer($duplicate, 1, 'USD');
        $this->assertNull($this->purchaseComparison()->previous_season_purchase_price);
        $pairing = app(PreviousSeasonRetailPriceService::class);
        $pairing->setPair($this->project, $this->product, 'manual', $this->pair->id);
        $this->assertEquals(5, $this->purchaseComparison()->previous_season_purchase_price);
        $pairing->setPair($this->project, $this->product, 'manual', $duplicate->id);
        $this->assertEquals(1, $this->purchaseComparison()->previous_season_purchase_price);
        $pairing->setPair($this->project, $this->product, 'none', null);
        $this->assertNull($this->purchaseComparison()->previous_season_purchase_price);
        $pairing->setPair($this->project, $this->product, 'auto', null);
        $this->assertNull($this->purchaseComparison()->previous_season_purchase_price);
    }

    public function test_previous_purchase_uses_matching_color_or_model_offers_never_another_color(): void
    {
        $currentColor = Color::create(['product_id' => $this->product->id, 'code' => 'NV', 'name_hu' => 'NAVY', 'active' => true]);
        $oldColor = Color::create(['product_id' => $this->pair->id, 'code' => 'NV', 'name_hu' => 'NAVY', 'active' => true]);
        $wrongColor = Color::create(['product_id' => $this->pair->id, 'code' => 'BK', 'name_hu' => 'BLACK', 'active' => true]);
        $this->offer($this->pair, 7, 'USD');
        $navy = $this->offer($this->pair, 5, 'USD', $oldColor->id);
        $this->offer($this->pair, .1, 'USD', $wrongColor->id);
        $this->row->update(['color_id' => $currentColor->id]);
        $this->assertEquals(5, $this->purchaseComparison()->previous_season_purchase_price);
        $navy->update(['active' => false]);
        $this->assertEquals(7, $this->purchaseComparison()->previous_season_purchase_price);
        $this->row->update(['color_id' => null]);
        $this->assertEquals(7, $this->purchaseComparison()->previous_season_purchase_price);
    }

    public function test_mixed_currency_missing_fx_is_not_silently_skipped_but_same_currency_needs_no_conversion(): void
    {
        $usd = $this->offer($this->pair, 10, 'USD');
        $this->offer($this->pair, 12, 'USD');
        $this->assertEquals(10, $this->purchaseComparison()->previous_season_purchase_price);
        $eur = $this->offer($this->pair, 1, 'EUR');
        $this->assertNull($this->purchaseComparison()->previous_season_purchase_price);
        $this->assertNull($this->purchaseComparison()->previous_season_purchase_currency);
        ExchangeRate::create(['season_id' => $this->previous->id, 'currency_id' => $usd->currency_id, 'rate_to_huf' => 380, 'active' => true]);
        $rate = ExchangeRate::create(['season_id' => $this->previous->id, 'currency_id' => $eur->currency_id, 'rate_to_huf' => 400, 'active' => true]);
        $this->assertEquals(1, $this->purchaseComparison()->previous_season_purchase_price);
        $this->assertSame('EUR', $this->purchaseComparison()->previous_season_purchase_currency);
        $rate->update(['active' => false]);
        $this->assertNull($this->purchaseComparison()->previous_season_purchase_price);
        $eur->update(['active' => false]);
        $this->assertEquals(10, $this->purchaseComparison()->previous_season_purchase_price);
    }

    public function test_current_purchase_does_not_substitute_inactive_or_unrelated_offers(): void
    {
        $current = $this->offer($this->product, 8, 'USD');
        $this->row->update(['product_purchase_price_id' => $current->getKey()]);
        $this->assertEquals(8, $this->purchaseComparison()->current_season_purchase_price);
        $current->update(['active' => false]);
        $this->offer($this->product, 1, 'USD');
        $this->assertNull($this->purchaseComparison()->current_season_purchase_price);
        $unrelated = $this->offer($this->pair, 2, 'USD');
        $this->row->update(['product_purchase_price_id' => $unrelated->getKey()]);
        $this->assertNull($this->purchaseComparison()->current_season_purchase_price);
        $this->row->update(['product_purchase_price_id' => null]);
        $this->assertNull($this->purchaseComparison()->current_season_purchase_price);
    }

    public function test_season_purchase_columns_support_sort_search_precision_and_numeric_export(): void
    {
        $current = $this->offer($this->product, 8.8, 'USD');
        $this->row->update(['product_purchase_price_id' => $current->getKey(), 'purchase_price' => 8]);
        $this->offer($this->pair, 5, 'USD');
        $other = $this->product($this->current, 'OTHERW27', 'OTHER');
        $oldOther = $this->product($this->previous, 'OTHERW26', 'OLD_OTHER');
        $otherOffer = $this->offer($other, 4, 'USD');
        $this->offer($oldOther, 9, 'USD');
        $otherRow = $this->row->replicate();
        $otherRow->product_id = $other->id;
        $otherRow->product_purchase_price_id = $otherOffer->getKey();
        $otherRow->save();
        $page = Livewire::test(PricingHufRetailCalculations::class)
            ->assertTableColumnExists('current_season_purchase_price')->assertTableColumnExists('previous_season_purchase_price')
            ->sortTable('current_season_purchase_price')->assertCanSeeTableRecords([$otherRow, $this->row], inOrder: true)
            ->sortTable('previous_season_purchase_price', 'desc')->assertCanSeeTableRecords([$otherRow, $this->row], inOrder: true)
            ->searchTableColumns(['current_season_purchase_price' => '8,8', 'previous_season_purchase_price' => '5'])->assertCountTableRecords(1)
            ->call('savePricingDecimalPlaces', ['current_season_purchase_price' => 2, 'previous_season_purchase_price' => 3]);
        $shown = $page->instance()->getFilteredTableQuery()->sole();
        $table = $page->instance()->getTable();
        $currentColumn = $table->getColumn('current_season_purchase_price')->record($shown);
        $priorColumn = $table->getColumn('previous_season_purchase_price')->record($shown);
        $this->assertSame('8,80 USD', $currentColumn->formatState($currentColumn->getState()));
        $this->assertSame('5,000 USD', $priorColumn->formatState($priorColumn->getState()));
        $this->assertTrue($currentColumn->isToggleable());
        $columns = [$currentColumn, $priorColumn, $table->getColumn('current_season_purchase_currency'), $table->getColumn('previous_season_purchase_currency')];
        $export = new AdminTableExport($page->instance()->getTableQueryForExport(), $columns, $page->instance()->pricingDecimalExportFormats($columns));
        $this->assertEquals([8.8, 5.0, 'USD', 'USD'], $export->map($shown));
        $this->assertFalse(is_string($export->map($shown)[0]));
        $this->assertFalse(is_string($export->map($shown)[1]));
        $this->assertSame(['A' => '#,##0.00', 'B' => '#,##0.000'], $export->columnFormats());
        $this->assertNull(Livewire::test(PricingForeignRetailCalculations::class)->instance()->getTable()->getColumn('current_season_purchase_price'));
    }

    public function test_overview_previous_purchase_uses_prior_fx_and_supports_sort_search_decimals_and_visible_column_export(): void
    {
        $usd = $this->offer($this->pair, 10.1234, 'USD');
        $eur = $this->offer($this->pair, 9, 'EUR');
        $this->offer($this->pair, .01, 'USD', active: false);
        foreach ([[$usd->currency_id, 380, 1000], [$eur->currency_id, 450, 100]] as [$currency, $priorRate, $currentRate]) {
            ExchangeRate::create(['season_id' => $this->previous->id, 'currency_id' => $currency, 'rate_to_huf' => $priorRate, 'active' => true]);
            ExchangeRate::create(['season_id' => $this->current->id, 'currency_id' => $currency, 'rate_to_huf' => $currentRate, 'active' => true]);
        }
        $cost = $this->overviewCost($this->product);
        $cost->update(['purchase_price' => 8, 'purchase_currency_id' => $usd->currency_id]);
        $other = $this->product($this->current, 'OTHERW27', 'OTHER');
        $otherPair = $this->product($this->previous, 'OTHERW26', 'PRIOR');
        $this->offer($otherPair, 5, 'EUR');
        $otherCost = $this->overviewCost($other);
        $before = [$cost->fresh()->getAttributes(), $this->row->fresh()->getAttributes(), $this->product->fresh()->getAttributes()];
        $page = Livewire::test(PricingProductOverview::class)
            ->assertTableColumnExists('previous_season_purchase_price')->assertTableColumnExists('previous_season_purchase_currency');
        $this->assertNull($page->instance()->getTable()->getColumn('current_season_purchase_price'));
        $this->assertNull($page->instance()->getTable()->getColumn('current_season_purchase_currency'));
        $shown = $page->instance()->getFilteredTableQuery()->whereKey($cost->id)->sole();
        $this->assertEqualsWithDelta(10.1234, $shown->previous_season_purchase_price, .000001);
        $this->assertSame('USD', $shown->previous_season_purchase_currency);
        $this->assertSame('8.0000', $shown->purchase_price);
        $this->assertArrayNotHasKey('current_season_purchase_price', $shown->getAttributes());
        $page->sortTable('previous_season_purchase_price', 'asc')->assertCanSeeTableRecords([$otherCost, $cost], inOrder: true)
            ->sortTable('previous_season_purchase_price', 'desc')->assertCanSeeTableRecords([$cost, $otherCost], inOrder: true)
            ->searchTableColumns(['previous_season_purchase_price' => '10,1234', 'previous_season_purchase_currency' => 'USD'])
            ->assertCountTableRecords(1)
            ->callAction('decimalPlaces', ['previous_season_purchase_price' => 3])->assertHasNoErrors();
        $table = $page->instance()->getTable();
        $column = $table->getColumn('previous_season_purchase_price')->record($shown);
        $this->assertSame('10,123 USD', $column->formatState($column->getState()));
        $this->assertTrue($column->isToggleable());
        $this->assertTrue($column->isNumeric());
        $names = ['previous_season_purchase_price', 'previous_season_purchase_currency', 'purchase_price'];
        $state = $page->instance()->tableColumns;
        foreach ($state as &$item) {
            $item['isToggled'] = in_array($item['name'], $names, true);
        }
        unset($item);
        $keyed = array_column($state, null, 'name');
        $state = [...array_map(fn ($name) => $keyed[$name], $names), ...array_values(array_diff_key($keyed, array_flip($names)))];
        $page->call('applyTableColumnManager', $state, true)->callTableAction('exportExcel')->assertFileDownloaded();
        $file = tempnam(sys_get_temp_dir(), 'overview-previous-purchase-');
        $previousBinder = Cell::getValueBinder();
        try {
            file_put_contents($file, base64_decode($page->effects['download']['content'], true));
            Cell::setValueBinder(new DefaultValueBinder);
            $sheet = IOFactory::load($file)->getActiveSheet();
            $this->assertSame('C', $sheet->getHighestColumn());
            $this->assertSame(2, $sheet->getHighestRow());
            $this->assertSame('Előző évi beszerzési ár', $sheet->getCell('A1')->getValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A2')->getDataType());
            $this->assertEqualsWithDelta(10.1234, $sheet->getCell('A2')->getValue(), .000001);
            $this->assertSame('#,##0.000', $sheet->getStyle('A2')->getNumberFormat()->getFormatCode());
            $this->assertSame('USD', $sheet->getCell('B2')->getValue());
            $this->assertEquals(8, $sheet->getCell('C2')->getValue());
        } finally {
            Cell::setValueBinder($previousBinder);
            unlink($file);
        }
        $this->assertSame($before, [$cost->fresh()->getAttributes(), $this->row->fresh()->getAttributes(), $this->product->fresh()->getAttributes()]);
    }

    public function test_overview_previous_purchase_obeys_pairing_and_color_and_does_not_replace_missing_data_with_zero(): void
    {
        $cost = $this->overviewCost($this->product);
        $currentColor = Color::create(['product_id' => $this->product->id, 'code' => 'NV', 'name_hu' => 'NAVY', 'active' => true]);
        $oldColor = Color::create(['product_id' => $this->pair->id, 'code' => 'NV', 'name_hu' => 'NAVY', 'active' => true]);
        $wrongColor = Color::create(['product_id' => $this->pair->id, 'code' => 'BK', 'name_hu' => 'BLACK', 'active' => true]);
        $colorCost = $this->overviewCost($this->product, $currentColor->id);
        $this->offer($this->pair, 9, 'USD');
        $colorOffer = $this->offer($this->pair, 7, 'USD', $oldColor->id);
        $this->offer($this->pair, .01, 'USD', $wrongColor->id);
        $duplicate = $this->product($this->previous, 'NACK', 'DUP');
        $this->offer($duplicate, 1, 'USD');
        $page = Livewire::test(PricingProductOverview::class);
        $this->assertNull($page->instance()->getFilteredTableQuery()->whereKey($cost->id)->sole()->previous_season_purchase_price);
        $pairing = app(PreviousSeasonRetailPriceService::class);
        $pairing->setPair($this->project, $this->product, 'manual', $this->pair->id);
        $rows = $page->instance()->getFilteredTableQuery()->get()->keyBy('id');
        $this->assertEquals(9, $rows[$cost->id]->previous_season_purchase_price);
        $this->assertEquals(7, $rows[$colorCost->id]->previous_season_purchase_price);
        $colorOffer->update(['purchase_price' => 0]);
        $this->assertEquals(0, $page->instance()->getFilteredTableQuery()->whereKey($colorCost->id)->sole()->previous_season_purchase_price);
        $colorOffer->update(['active' => false]);
        $this->assertEquals(9, $page->instance()->getFilteredTableQuery()->whereKey($colorCost->id)->sole()->previous_season_purchase_price);
        $pairing->setPair($this->project, $this->product, 'none', null);
        $shown = $page->instance()->getFilteredTableQuery()->whereKey($cost->id)->sole();
        $this->assertNull($shown->previous_season_purchase_price);
        $this->assertNull($shown->previous_season_purchase_currency);
        $columns = [$page->instance()->getTable()->getColumn('previous_season_purchase_price'), $page->instance()->getTable()->getColumn('previous_season_purchase_currency')];
        $this->assertSame([null, null], (new AdminTableExport($page->instance()->getTableQueryForExport(), $columns))->map($shown));
        $pairing->setPair($this->project, $this->product, 'manual', $this->pair->id);
        $this->offer($this->pair, 1, 'EUR'); // Mixed currencies, no historical FX: do not guess.
        $this->assertNull($page->instance()->getFilteredTableQuery()->whereKey($cost->id)->sole()->previous_season_purchase_price);
    }

    private function overviewCost(Product $product, ?int $colorId = null): PricingCalculationRow
    {
        $cost = $this->row->replicate();
        $cost->product_id = $product->id;
        $cost->color_id = $colorId;
        $cost->price_type = 'cost';
        $cost->price_list_id = null;
        $cost->calculated_price = 100;
        $cost->save();

        return $cost;
    }

    public function test_season_purchase_comparison_has_no_per_row_database_queries(): void
    {
        for ($index = 1; $index <= 30; $index++) {
            $current = $this->product($this->current, 'COMPARE'.$index.'W27', 'C'.$index);
            $prior = $this->product($this->previous, 'COMPARE'.$index.'W26', 'P'.$index);
            $offer = $this->offer($current, 8, 'USD');
            $this->offer($prior, 5, 'USD');
            $row = $this->row->replicate();
            $row->product_id = $current->id;
            $row->product_purchase_price_id = $offer->getKey();
            $row->save();
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $rows = app(RetailSeasonPurchasePriceComparison::class)->addColumns(
                PricingCalculationRow::where('pricing_project_id', $this->project->id), $this->current->id,
            )->get();
            $this->assertCount(31, $rows);
            $this->assertCount(30, $rows->whereNotNull('previous_season_purchase_price'));
            $this->assertLessThanOrEqual(8, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
    }

    private function purchaseComparison(): PricingCalculationRow
    {
        return app(RetailSeasonPurchasePriceComparison::class)->addColumns(PricingCalculationRow::whereKey($this->row->id), $this->current->id)->sole();
    }

    private function offer(Product $product, float $price, string $currency, ?int $color = null, bool $active = true): ProductPurchasePrice
    {
        $currency = Currency::firstOrCreate(['code' => $currency], ['name' => $currency, 'active' => true]);
        $supplier = Supplier::create(['erp_partner_code' => 'OFFER'.(Supplier::count() + 1), 'name' => 'Teszt ajánlat', 'active' => true]);

        return ProductPurchasePrice::create(['product_id' => $product->id, 'color_id' => $color, 'currency_id' => $currency->id,
            'supplier_id' => $supplier->getKey(), 'purchase_price' => $price, 'active' => $active]);
    }

    private function product(Season $season, string $name, string $code): Product
    {
        return Product::create(['season_id' => $season->id, 'item_main_group_id' => ItemMainGroup::firstOrFail()->id,
            'model_code' => $code, 'name_hu' => $name, 'active' => true]);
    }
}

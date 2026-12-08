<?php

namespace Tests\Feature;

use App\Exports\AdminTableExport;
use App\Filament\Pages\PricingCostCalculations;
use App\Filament\Pages\PricingDistributorCalculations;
use App\Filament\Pages\PricingForeignRetailCalculations;
use App\Filament\Pages\PricingHufRetailCalculations;
use App\Filament\Pages\PricingProductOverview;
use App\Filament\Pages\PricingProductWorkspace;
use App\Filament\Pages\PricingWholesaleCalculations;
use App\Filament\Resources\PricingCalculationErrors\Pages\ListPricingCalculationErrors;
use App\Filament\Resources\PricingCalculationRows\Pages\ListPricingCalculationRows;
use App\Filament\Resources\PricingProjects\Pages\EditPricingProject;
use App\Filament\Resources\PricingProjects\Pages\ListPricingProjects;
use App\Filament\Resources\PricingProjects\Pages\SelectPricingProjectProducts;
use App\Filament\Resources\PricingProjects\Pages\ViewPricingProject;
use App\Filament\Resources\PricingProjects\RelationManagers\ProductsRelationManager;
use App\Filament\Support\ProductPricingNavigation;
use App\Models\Brand;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\ItemMainGroup;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\PricingCalculationError;
use App\Models\PricingCalculationRow;
use App\Models\PricingParameter;
use App\Models\PricingProject;
use App\Models\PricingRoundingRule;
use App\Models\Product;
use App\Models\ProductPurchasePrice;
use App\Models\Season;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Pricing\CostCalculationService;
use App\Services\Pricing\HufRetailCalculationService;
use App\Services\Pricing\PricingProjectCalculationService;
use App\Services\Pricing\PricingProjectPublicationService;
use App\Services\Pricing\ProductPricingService;
use DomainException;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Livewire\Mechanisms\ExtendBlade\ExtendBlade;
use Maatwebsite\Excel\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductPricingWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private PricingProject $project;

    private Product $product;

    private Product $other;

    private array $lists;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'active' => true]);
        $huf = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $eur = Currency::create(['code' => 'EUR', 'name' => 'Euró', 'active' => true]);
        $usd = Currency::create(['code' => 'USD', 'name' => 'Dollár', 'active' => true]);
        foreach ([[$eur, 400], [$usd, 380]] as [$currency, $rate]) {
            ExchangeRate::create(['season_id' => $season->id, 'currency_id' => $currency->id, 'rate_to_huf' => $rate, 'active' => true]);
        }
        $group = ItemMainGroup::create(['code' => 'BAG', 'name' => 'Táska', 'active' => true]);
        $supplier = Supplier::create(['erp_partner_code' => 'SUPP', 'name' => 'Beszállító', 'country_code' => 'CN', 'active' => true]);
        foreach (['TEST' => 'product', 'OTHER' => 'other'] as $code => $property) {
            $brand = Brand::create(['code' => $code, 'name' => $code, 'active' => true]);
            $this->{$property} = Product::create(['season_id' => $season->id, 'model_code' => $code, 'name_hu' => $code,
                'item_main_group_id' => $group->id, 'brand_id' => $brand->id, 'catalog_group_name_hu' => $code, 'active' => true]);
            ProductPurchasePrice::create(['product_id' => $this->{$property}->id, 'supplier_id' => $supplier->supplier_id,
                'currency_id' => $usd->id, 'purchase_price' => 10, 'active' => true]);
        }
        $this->project = PricingProject::create(['season_id' => $season->id, 'name' => 'Teszt', 'status' => 'active', 'active' => true]);
        $this->project->products()->attach([$this->product->id, $this->other->id]);
        foreach (['shipping_cost_percent' => 8, 'customs_percent' => 12, 'retail_multiplier' => 4.7,
            'country_multiplier' => 1.1, 'wholesale_margin' => 2.5, 'distributor_discount' => 10, 'outlet_discount' => 30] as $type => $value) {
            PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => $type,
                'scope_type' => 'global', 'currency_id' => $type === 'outlet_discount' ? $huf->id : null, 'value' => $value, 'active' => true]);
        }
        foreach (['rh' => ['retail', $huf, null], 're' => ['retail', $eur, null],
            'wh' => ['wholesale', $huf, 'rh'], 'we' => ['wholesale', $eur, 're'],
            'de' => ['distributor', $eur, 'we'], 'oh' => ['outlet', $huf, 'rh']] as $key => [$type, $currency, $source]) {
            $data = ['code' => strtoupper($key), 'name_hu' => $key, 'type' => $type, 'currency_id' => $currency->id, 'active' => true];
            if ($source) {
                $data[match ($type) {
                    'wholesale' => 'retail_price_list_id', 'distributor' => 'source_wholesale_price_list_id', 'outlet' => 'source_retail_price_list_id'
                }] = $this->lists[$source]->id;
            }
            $this->lists[$key] = PriceList::create($data);
            PricingRoundingRule::create(['pricing_project_id' => $this->project->id, 'name' => $key, 'price_type' => $type,
                'price_list_id' => $this->lists[$key]->id, 'currency_id' => $currency->id,
                'round_to' => $currency->code === 'HUF' ? ($type === 'wholesale' ? 100 : 1000) : ($type === 'retail' ? 1 : .01),
                'mode' => 'nearest', 'adjustment' => $currency->code === 'HUF' ? ($type === 'wholesale' ? 0 : -10) : ($type === 'retail' ? -.05 : 0), 'active' => true]);
        }
        app(CostCalculationService::class)->recalculate($this->project);
        app(HufRetailCalculationService::class)->recalculate($this->project);
    }

    private function settings(): array
    {
        return app(ProductPricingService::class)->open($this->project, $this->product);
    }

    public function test_product_editor_query_profile(): void
    {
        $settings = $this->settings();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'ms' => $query->time];
        });
        $start = hrtime(true);
        app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertNotEmpty($queries);
        // Same six-list fixture previously executed 419 queries. No wall-time bound on SQLite.
        $this->assertLessThan(280, count($queries));
        if (getenv('PRICING_QUERY_PROFILE') === '1') {
            $groups = [];
            foreach ($queries as $query) {
                $groups[$query['sql']] = ($groups[$query['sql']] ?? 0) + 1;
            }
            arsort($groups);
            File::put(base_path('.tmp/product-editor-profile.json'), json_encode([
                'count' => count($queries), 'wall_ms' => (hrtime(true) - $start) / 1e6,
                'sql_ms' => array_sum(array_column($queries, 'ms')), 'top' => array_slice($groups, 0, 15, true),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
    }

    public function test_preview_input_cache_does_not_leak_into_the_next_save(): void
    {
        $settings = $this->settings();
        $input = $settings['data'];
        $input['parameters']['list_'.$this->lists['rh']->id] = 5;
        $input['parameters']['list_'.$this->lists['re']->id] = 1.3;
        $service = app(ProductPricingService::class);
        $preview = $service->preview($this->project, $this->product, $input, $settings['fingerprint']);
        $this->assertEquals(22990, collect($preview['prices'])->firstWhere('list', 'RH')['final']);
        $saved = $service->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertEquals(21990, collect($saved['prices'])->firstWhere('list', 'RH')['final']);
        $this->assertEquals(59.95, collect($saved['prices'])->firstWhere('list', 'RE')['final']);
    }

    public function test_all_pricing_grids_display_search_sort_and_export_current_product_exclusivity(): void
    {
        $value = 'B'.str_repeat('Ő', 99);
        $this->product->update(['exclusivity' => $value]);
        $this->other->update(['exclusivity' => 'A partner']);
        $this->assertSame(0, app(PricingProjectCalculationService::class)->calculate($this->project)['failed']);
        foreach ([PricingCostCalculations::class, PricingHufRetailCalculations::class, PricingForeignRetailCalculations::class,
            PricingWholesaleCalculations::class, PricingDistributorCalculations::class, ListPricingCalculationRows::class,
            PricingProductOverview::class, PricingProductWorkspace::class] as $class) {
            $page = Livewire::test($class)->assertTableColumnExists('product.exclusivity')
                ->sortTable('product.exclusivity', 'asc');
            $column = $page->instance()->getTable()->getColumn('product.exclusivity');
            $this->assertSame('Exkluzivitás', $column->getLabel());
            $this->assertTrue($column->isToggleable());
            $this->assertTrue($column->isSearchable());
            $this->assertTrue($column->isSortable());
            $this->assertSame($this->other->id, $page->instance()->getFilteredSortedTableQuery()->first()->product_id, $class);
            $page->searchTableColumns(['product.exclusivity' => 'ŐŐ']);
            $rows = $page->instance()->getFilteredTableQuery()->get();
            $this->assertSame([$this->product->id], $rows->pluck('product_id')->unique()->values()->all(), $class);
            $export = new AdminTableExport($page->instance()->getTableQueryForExport(), [$column]);
            $this->assertSame(['Exkluzivitás'], $export->headings());
            $this->assertSame([$value], $export->map($rows->first()));
            // No price recalculation is necessary to show a changed master value.
            $this->product->update(['exclusivity' => 'Friss jelölés']);
            $this->assertSame(['Friss jelölés'], $export->map($rows->first()->fresh()));
            $this->product->update(['exclusivity' => $value]);
        }
    }

    public function test_project_product_lists_and_pricing_errors_also_include_exclusivity(): void
    {
        $this->product->update(['exclusivity' => 'B partner']);
        $this->other->update(['exclusivity' => 'A partner']);
        Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => EditPricingProject::class])
            ->assertTableColumnExists('exclusivity')->sortTable('exclusivity')
            ->assertCanSeeTableRecords([$this->other, $this->product], inOrder: true)
            ->searchTable('B partner')->assertCountTableRecords(1)->assertCanSeeTableRecords([$this->product]);
        $this->project->products()->detach();
        Livewire::test(SelectPricingProjectProducts::class, ['record' => $this->project->id])
            ->assertTableColumnExists('exclusivity')->sortTable('exclusivity')
            ->assertCanSeeTableRecords([$this->other, $this->product], inOrder: true)
            ->searchTable('B partner')->assertCountTableRecords(1)->assertCanSeeTableRecords([$this->product]);
        foreach ([$this->product, $this->other] as $product) {
            PricingCalculationError::create(['pricing_project_id' => $this->project->id, 'product_id' => $product->id,
                'run_id' => (string) Str::uuid(), 'price_type' => 'cost', 'severity' => 'error', 'message' => 'Teszt hiba']);
        }
        $page = Livewire::test(ListPricingCalculationErrors::class)->assertTableColumnExists('product.exclusivity')
            ->sortTable('product.exclusivity')->searchTableColumns(['product.exclusivity' => 'B partner'])->assertCountTableRecords(1);
        $column = $page->instance()->getTable()->getColumn('product.exclusivity');
        $this->assertSame(['B partner'], (new AdminTableExport($page->instance()->getTableQueryForExport(), [$column]))
            ->map($page->instance()->getFilteredTableQuery()->first()));
    }

    private function approve(): array
    {
        $settings = $this->settings();

        return app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
    }

    public function test_preview_recalculates_all_levels_but_rolls_back_every_change(): void
    {
        $settings = $this->settings();
        $settings['data']['parameters'][array_key_first($settings['data']['parameters'])] = '15,5';
        $result = app(ProductPricingService::class)->preview($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertCount(6, $result['prices']);
        $this->assertGreaterThan(4596.48, $result['costs'][0]['price']);
        $this->assertSame($settings['fingerprint'], $this->settings()['fingerprint']);
        $this->assertDatabaseCount('pricing_calculation_rows', 4);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('pricing_calculation_errors', 0);
    }

    public function test_foreign_manual_prices_use_configured_multiplier_not_manual_or_rounded_huf_price(): void
    {
        $settings = $this->settings();
        $settings['data']['manual'][$this->lists['rh']->id.'_0'] = 19990;
        $settings['data']['manual'][$this->lists['re']->id.'_0'] = 70;
        $values = app(ProductPricingService::class)->foreignRetailManualPrices($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        // 4596.48 * 4.7 * 1.1 / 400 = 59.409504 -> 59 - .05.
        $this->assertSame([$this->lists['re']->id.'_0' => '58.95'], $values);
        $this->assertSame($settings['fingerprint'], $this->settings()['fingerprint']);
        $this->assertDatabaseCount('pricing_calculation_rows', 4);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('pricing_calculation_errors', 0);
    }

    public function test_foreign_manual_fill_uses_unsaved_inputs_and_each_target_rounding_rule(): void
    {
        $czk = Currency::create(['code' => 'CZK', 'name' => 'Korona', 'active' => true]);
        ExchangeRate::create(['season_id' => $this->project->season_id, 'currency_id' => $czk->id, 'rate_to_huf' => 16, 'active' => true]);
        $list = PriceList::create(['code' => 'RC', 'name_hu' => 'CZK kisker', 'type' => 'retail', 'currency_id' => $czk->id, 'active' => true]);
        PricingRoundingRule::create(['pricing_project_id' => $this->project->id, 'name' => 'CZK', 'price_type' => 'retail',
            'price_list_id' => $list->id, 'currency_id' => $czk->id, 'round_to' => 100, 'mode' => 'down', 'adjustment' => -1, 'active' => true]);
        $settings = $this->settings();
        $settings['data']['purchase_prices'][array_key_first($settings['data']['purchase_prices'])] = '12';
        $settings['data']['parameters']['list_'.$this->lists['rh']->id] = '5';
        $settings['data']['parameters']['list_'.$this->lists['re']->id] = '1,2';
        $settings['data']['manual'][$this->lists['rh']->id.'_0'] = 19990;
        $values = app(ProductPricingService::class)->foreignRetailManualPrices($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        // Current unsaved cost = 12 * 380 * 1.08 * 1.12 = 5515.776.
        $this->assertSame('82.95', $values[$this->lists['re']->id.'_0']);
        // CZK retains its own 1.1 multiplier and rounds down to 100, then subtracts 1.
        $this->assertSame('1799', $values[$list->id.'_0']);
        $this->assertCount(2, $values);
        $this->assertSame($settings['fingerprint'], $this->settings()['fingerprint']);
    }

    public function test_foreign_manual_fill_rejects_stale_editor_and_rolls_back_on_invalid_rounding(): void
    {
        $service = app(ProductPricingService::class);
        $settings = $this->settings();
        PricingRoundingRule::where('price_list_id', $this->lists['re']->id)->update(['adjustment' => -1000]);
        $before = $this->settings();
        foreach ([$settings, $before] as $input) {
            try {
                $service->foreignRetailManualPrices($this->project, $this->product, $input['data'], $input['fingerprint']);
                $this->fail('Invalid or stale input must not yield manual prices.');
            } catch (DomainException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertSame($before['fingerprint'], $this->settings()['fingerprint']);
            $this->assertDatabaseCount('pricing_calculation_rows', 4);
            $this->assertDatabaseCount('pricing_calculation_errors', 0);
        }
    }

    public function test_product_editor_displays_published_previous_season_prices_for_each_list(): void
    {
        $previousSeason = Season::create(['code' => 'W26', 'name' => 'Tél 26', 'active' => false]);
        $prior = Product::create(['model_code' => 'OLD', 'name_hu' => 'TESTW26', 'season_id' => $previousSeason->id,
            'brand_id' => $this->product->brand_id, 'item_main_group_id' => $this->product->item_main_group_id, 'active' => true]);
        foreach (['rh' => 17990, 're' => 49.95, 'wh' => 7200, 'we' => 20, 'de' => 18] as $key => $value) {
            PriceListItem::create(['price_list_id' => $this->lists[$key]->id, 'product_id' => $prior->id,
                'season_id' => $previousSeason->id, 'net_price' => $value]);
        }
        $settings = $this->settings();
        $preview = app(ProductPricingService::class)->preview($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $prices = collect($preview['prices'])->keyBy('list');
        foreach (['RH' => 17990, 'RE' => 49.95, 'WH' => 7200, 'WE' => 20, 'DE' => 18] as $code => $value) {
            $this->assertEquals($value, $prices[$code]['previous_season_price']);
            $this->assertSame('W26', $prices[$code]['previous_season_price_season_code']);
        }
        $this->assertNull($prices['OH']['previous_season_price']);
        // Manual pairing overrides the automatic name match; disabling it must not guess a price.
        $this->product->update(['previous_season_match_override' => true, 'previous_season_product_id' => null]);
        $settings = $this->settings();
        $preview = app(ProductPricingService::class)->preview($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertSame([null], array_values(array_unique(array_column($preview['prices'], 'previous_season_price'))));
        $this->product->update(['previous_season_product_id' => $prior->id]);
        $this->assertEquals(17990, collect($this->settings()['initial_preview']['prices'])->firstWhere('list', 'RH')['previous_season_price']);
    }

    public function test_product_editor_marks_a_price_sourced_from_two_seasons_back(): void
    {
        $older = Season::create(['code' => 'W25', 'name' => 'Tél 25', 'active' => false]);
        $prior = Product::create(['model_code' => 'OLDER', 'name_hu' => 'TEST25', 'season_id' => $older->id,
            'brand_id' => $this->product->brand_id, 'item_main_group_id' => $this->product->item_main_group_id]);
        PriceListItem::create(['price_list_id' => $this->lists['rh']->id, 'product_id' => $prior->id,
            'season_id' => $older->id, 'net_price' => 15990]);
        $shown = collect($this->settings()['initial_preview']['prices'])->firstWhere('list', 'RH');
        $this->assertEquals(15990, $shown['previous_season_price']);
        $this->assertSame('W25', $shown['previous_season_price_season_code']);
    }

    public function test_foreign_manual_fill_in_modal_is_preview_only_until_explicit_save(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $page = Livewire::test(PricingProductWorkspace::class)->mountTableAction('editProductPricing', $cost)
            ->set('pricingEditor.manual.'.$this->lists['rh']->id.'_0', '19990');
        $fingerprint = $this->settings()['fingerprint'];
        $html = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Előző szezon ára', $html);
        $this->assertStringContainsString('wire:click="fillForeignRetailManualPrices"', $html);
        $page->call('fillForeignRetailManualPrices')->assertHasNoErrors();
        $this->assertNull($page->instance()->pricingEditorError);
        $this->assertSame('58.95', $page->instance()->pricingEditor['manual'][$this->lists['re']->id.'_0']);
        $this->assertSame('19990', $page->instance()->pricingEditor['manual'][$this->lists['rh']->id.'_0']);
        $this->assertSame($fingerprint, $this->settings()['fingerprint']);
        $page->callMountedTableAction()->assertHasNoErrors();
        $foreign = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['re']->id)->sole();
        $this->assertEquals(58.95, $foreign->manual_price);
        $this->assertEquals(58.95, $foreign->final_price);
        $this->assertEquals(54.95, $foreign->calculated_price);
        $this->assertFalse($foreign->requires_review);
        $this->assertDatabaseCount('price_list_items', 0);
        $page->call('fillForeignRetailManualPrices')->assertForbidden();
    }

    public function test_foreign_manual_fill_uses_the_selected_huf_source_list_multiplier(): void
    {
        $source = PriceList::create(['code' => 'RH2', 'name_hu' => 'Másik HUF', 'type' => 'retail',
            'currency_id' => $this->lists['rh']->currency_id, 'active' => true]);
        $rule = PricingRoundingRule::where('price_list_id', $this->lists['rh']->id)->sole()->replicate();
        $rule->price_list_id = $source->id;
        $rule->name = 'RH2';
        $rule->save();
        PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => 'retail_multiplier',
            'scope_type' => 'global', 'price_list_id' => $source->id, 'value' => 3, 'active' => true]);
        $settings = $this->settings();
        $settings['data']['sources'][$this->lists['re']->id] = $source->id;
        $settings['data']['manual'][$source->id.'_0'] = 9990;
        $values = app(ProductPricingService::class)->foreignRetailManualPrices($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertSame([$this->lists['re']->id.'_0' => '37.95'], $values);
        $this->assertSame($settings['fingerprint'], $this->settings()['fingerprint']);
        $preview = app(ProductPricingService::class)->preview($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertEqualsWithDelta(3.3, collect($preview['prices'])->firstWhere('list', 'RE')['expected_retail_multiplier'], .000001);
    }

    public function test_foreign_manual_fill_calculates_each_color_from_its_own_cost(): void
    {
        $color = Color::create(['product_id' => $this->product->id, 'code' => 'NV', 'name_hu' => 'NAVY', 'active' => true]);
        $purchase = $this->product->purchasePrices()->firstOrFail()->replicate();
        $purchase->color_id = $color->id;
        $purchase->purchase_price = 8;
        $purchase->save();
        $settings = $this->settings();
        $values = app(ProductPricingService::class)->foreignRetailManualPrices($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertSame('58.95', $values[$this->lists['re']->id.'_0']);
        $this->assertSame('47.95', $values[$this->lists['re']->id.'_'.$color->id]);
        $this->assertCount(2, $values);
        $this->assertSame($settings['fingerprint'], $this->settings()['fingerprint']);
    }

    public function test_failed_manual_fill_preserves_editor_values_and_previous_preview(): void
    {
        $retail = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'retail')->firstOrFail();
        $page = Livewire::test(PricingHufRetailCalculations::class)->call('mountAction', 'productPricing', ['record_id' => $retail->id]);
        $input = $page->instance()->pricingEditor;
        $preview = $page->instance()->pricingEditorPreview;
        PricingParameter::where('parameter_type', 'country_multiplier')->update(['value' => 1.2]);
        $page->call('fillForeignRetailManualPrices');
        $this->assertNotNull($page->instance()->pricingEditorError);
        $this->assertSame($input, $page->instance()->pricingEditor);
        $this->assertSame($preview, $page->instance()->pricingEditorPreview);
        $this->assertDatabaseCount('pricing_calculation_rows', 4);
    }

    public function test_one_approval_updates_only_selected_product_and_all_prices_are_current(): void
    {
        $otherBefore = PricingCalculationRow::where('product_id', $this->other->id)->get()->toArray();
        $settings = $this->settings();
        $shipping = array_key_first($settings['data']['parameters']);
        $settings['data']['parameters'][$shipping] = 15;
        $settings['data']['parameters']['list_'.$this->lists['oh']->id] = 35;
        $result = app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertCount(6, $result['prices']);
        $this->assertSame($otherBefore, PricingCalculationRow::where('product_id', $this->other->id)->get()->toArray());
        $this->assertSame(6, PricingCalculationRow::where('product_id', $this->product->id)->where('status', 'approved')->where('requires_review', false)->count());
        $this->assertDatabaseHas('pricing_parameters', ['product_id' => $this->product->id, 'scope_type' => 'product', 'value' => 15]);
        $this->assertDatabaseHas('pricing_parameters', ['product_id' => null, 'scope_type' => 'global', 'value' => 8]);
        foreach (PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', '!=', 'cost')->get() as $row) {
            $this->assertFalse($row->needsPricingAttention());
        }
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_manual_retail_price_is_used_by_wholesale_and_distributor(): void
    {
        $settings = $this->settings();
        $settings['data']['manual'][$this->lists['re']->id.'_0'] = '80,00';
        app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $this->assertDatabaseHas('pricing_calculation_rows', ['product_id' => $this->product->id, 'price_list_id' => $this->lists['re']->id, 'final_price' => 80, 'status' => 'modified_approved']);
        $this->assertDatabaseHas('pricing_calculation_rows', ['product_id' => $this->product->id, 'price_list_id' => $this->lists['we']->id, 'final_price' => 32]);
        $this->assertDatabaseHas('pricing_calculation_rows', ['product_id' => $this->product->id, 'price_list_id' => $this->lists['de']->id, 'final_price' => 28.8]);
    }

    public function test_invalid_outlet_rolls_back_purchase_parameters_prices_and_approvals(): void
    {
        $settings = $this->settings();
        $id = array_key_first($settings['data']['purchase_prices']);
        $settings['data']['purchase_prices'][$id] = 20;
        $settings['data']['parameters']['list_'.$this->lists['oh']->id] = 40;
        $settings['data']['manual'][$this->lists['oh']->id.'_0'] = 99999;
        try {
            app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
            $this->fail('Invalid outlet must reject the whole approval.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('minimum', $exception->getMessage());
        }
        $this->assertSame($settings['fingerprint'], $this->settings()['fingerprint']);
        $this->assertSame('10.0000', ProductPurchasePrice::findOrFail($id)->purchase_price);
    }

    public function test_concurrent_change_rejects_stale_editor(): void
    {
        $settings = $this->settings();
        PricingParameter::where('parameter_type', 'retail_multiplier')->first()->update(['value' => 5]);
        $this->expectException(DomainException::class);
        app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
    }

    public function test_overview_is_read_only_sortable_searchable_and_exports_numeric_multipliers(): void
    {
        $this->approve();
        $page = Livewire::test(PricingProductOverview::class)->assertSuccessful()->assertSee('Termékek összes ára');
        $this->assertSame([], $page->instance()->getTable()->getRecordActions());
        $price = 'overview_'.$this->lists['we']->id.'_price';
        $ratio = 'overview_'.$this->lists['we']->id.'_cost_ratio';
        $cost = $page->instance()->getTableRecords()->firstWhere('product_id', $this->product->id);
        $this->assertNotNull($cost);
        $this->assertGreaterThan(0, $cost->{$ratio});
        $this->assertEqualsWithDelta((float) $cost->{$price} * 400 / (float) $cost->final_price, $cost->{$ratio}, .000001);
        $prefix = 'overview_'.$this->lists['de']->id.'_';
        $retail = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['re']->id)->firstOrFail();
        $wholesale = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['we']->id)->firstOrFail();
        $distributor = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['de']->id)->firstOrFail();
        $this->assertEqualsWithDelta((float) $retail->final_price / (float) $distributor->final_price, $cost->{$prefix.'retail_ratio'}, .000001);
        $this->assertEqualsWithDelta((float) $wholesale->final_price / (float) $distributor->final_price, $cost->{$prefix.'wholesale_ratio'}, .000001);
        $this->assertEqualsWithDelta((float) $distributor->final_price * 400 / (float) $cost->final_price, $cost->{$prefix.'cost_ratio'}, .000001);
        $page->sortTable($price)->searchTableColumns([$price => (string) $cost->{$price}])->assertCanSeeTableRecords([$cost]);
        $page->call('savePricingDecimalPlaces', [$ratio => 2]);
        $column = $page->instance()->getTable()->getColumn($ratio);
        $export = new AdminTableExport($page->instance()->getFilteredTableQuery(), [$column]);
        $this->assertIsFloat($export->map($cost)[0]);
    }

    public function test_overview_shows_each_retail_calculated_price_independently_of_manual_and_retained_prices(): void
    {
        $this->assertSame(0, app(PricingProjectCalculationService::class)->calculate($this->project)['failed']);
        $rows = [];
        foreach (['rh' => [12345.6789, 23456.7891], 're' => [39.9567, 11.4599]] as $key => $values) {
            foreach ([$this->product, $this->other] as $index => $product) {
                $row = PricingCalculationRow::where('product_id', $product->id)->where('price_list_id', $this->lists[$key]->id)->sole();
                $row->update(['calculated_price' => $values[$index], 'manual_price' => $key === 'rh' ? 9000 + $index : null,
                    'retained_price' => $key === 're' ? 50 + $index : null]);
                $rows[$key][$index] = $row->fresh()->getAttributes();
            }
        }
        $page = Livewire::test(PricingProductOverview::class);
        $huf = 'overview_'.$this->lists['rh']->id.'_calculated_price';
        $eur = 'overview_'.$this->lists['re']->id.'_calculated_price';
        $page->assertTableColumnExists($huf)->assertTableColumnExists($eur);
        $this->assertNull($page->instance()->getTable()->getColumn('overview_'.$this->lists['we']->id.'_calculated_price'));
        $shown = $page->instance()->getFilteredTableQuery()->get()->keyBy('product_id');
        $first = $shown[$this->product->id];
        $this->assertEqualsWithDelta(12345.6789, $first->{$huf}, .000001);
        $this->assertEqualsWithDelta(39.9567, $first->{$eur}, .000001);
        $this->assertEquals(9000, $first->{'overview_'.$this->lists['rh']->id.'_price'});
        $this->assertEquals(50, $first->{'overview_'.$this->lists['re']->id.'_price'});
        $this->assertEqualsWithDelta(9000 / (float) $first->final_price, $first->{'overview_'.$this->lists['rh']->id.'_cost_ratio'}, .000001);
        $page->sortTable($huf, 'asc');
        $this->assertSame($this->product->id, $page->instance()->getFilteredSortedTableQuery()->first()->product_id);
        $page->sortTable($eur, 'asc');
        $this->assertSame($this->other->id, $page->instance()->getFilteredSortedTableQuery()->first()->product_id);
        $page->sortTable($huf, 'desc');
        $this->assertSame($this->other->id, $page->instance()->getFilteredSortedTableQuery()->first()->product_id);
        $page->searchTableColumns([$huf => '12345,6789'])->assertCountTableRecords(1);
        $page->callAction('decimalPlaces', [$huf => 0, $eur => 2])->assertHasNoErrors();
        $columns = [$page->instance()->getTable()->getColumn($huf)->record($first), $page->instance()->getTable()->getColumn($eur)->record($first)];
        $this->assertSame('12 346', $columns[0]->formatState($columns[0]->getState()));
        $this->assertSame('39,96', $columns[1]->formatState($columns[1]->getState()));
        $export = new AdminTableExport($page->instance()->getTableQueryForExport(), $columns, $page->instance()->pricingDecimalExportFormats($columns));
        $this->assertSame(['RH – Kalkulált kisker HUF', 'RE – Kalkulált kisker EUR'], $export->headings());
        $this->assertSame([12345.6789, 39.9567], $export->map($first));
        $this->assertSame(['A' => '#,##0', 'B' => '#,##0.00'], $export->columnFormats());
        $previousBinder = Cell::getValueBinder();
        $bytes = \Maatwebsite\Excel\Facades\Excel::raw($export, Excel::XLSX);
        $file = tempnam(sys_get_temp_dir(), 'calculated-retail-test-');
        try {
            file_put_contents($file, $bytes);
            Cell::setValueBinder(new DefaultValueBinder);
            $sheet = IOFactory::load($file)->getActiveSheet();
            foreach (['A2' => 12345.6789, 'B2' => 39.9567] as $cell => $expected) {
                $this->assertSame('n', $sheet->getCell($cell)->getDataType());
                $this->assertEqualsWithDelta($expected, $sheet->getCell($cell)->getValue(), .000001);
            }
        } finally {
            Cell::setValueBinder($previousBinder);
            unlink($file);
        }
        foreach ($rows as $key => $values) {
            foreach ($values as $before) {
                $this->assertSame($before, PricingCalculationRow::findOrFail($before['id'])->getAttributes());
            }
        }
    }

    public function test_overview_calculated_retail_prices_are_color_list_and_project_scoped_and_keep_zero_and_missing_values(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->sole();
        $retail = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['rh']->id)->sole();
        $retail->update(['calculated_price' => 111.1234]);
        $color = Color::create(['product_id' => $this->product->id, 'code' => 'NV', 'name_hu' => 'NAVY', 'active' => true]);
        $colorCost = $cost->replicate();
        $colorCost->color_id = $color->id;
        $colorCost->save();
        $colorRetail = $retail->replicate();
        $colorRetail->color_id = $color->id;
        $colorRetail->calculated_price = 0;
        $colorRetail->manual_price = 999;
        $colorRetail->save();
        $secondList = $this->lists['rh']->replicate();
        $secondList->code = 'RH_SECOND';
        $secondList->save();
        $secondRetail = $retail->replicate();
        $secondRetail->price_list_id = $secondList->id;
        $secondRetail->calculated_price = 333;
        $secondRetail->save();
        $otherProject = $this->project->replicate();
        $otherProject->save();
        $unrelated = $retail->replicate();
        $unrelated->pricing_project_id = $otherProject->id;
        $unrelated->calculated_price = 1;
        $unrelated->save();
        PricingCalculationRow::where('product_id', $this->other->id)->where('price_list_id', $this->lists['rh']->id)->delete();
        $name = 'overview_'.$this->lists['rh']->id.'_calculated_price';
        $secondName = 'overview_'.$secondList->id.'_calculated_price';
        $page = Livewire::test(PricingProductOverview::class)->call('selectPricingProject', $this->project->id);
        $rows = $page->instance()->getFilteredTableQuery()->get()->keyBy('id');
        $this->assertEqualsWithDelta(111.1234, $rows[$cost->id]->{$name}, .000001);
        $this->assertEquals(333, $rows[$cost->id]->{$secondName});
        $this->assertEquals(0, $rows[$colorCost->id]->{$name});
        $this->assertNull($rows[$colorCost->id]->{$secondName});
        $missing = $rows->firstWhere('product_id', $this->other->id);
        $this->assertNull($missing->{$name});
        $column = $page->instance()->getTable()->getColumn($name);
        $this->assertSame([null], (new AdminTableExport($page->instance()->getTableQueryForExport(), [$column]))->map($missing));
        $this->assertTrue($column->isToggleable());
        $this->assertTrue($column->isNumeric());
    }

    public function test_overview_purchase_target_matches_each_huf_retail_list_with_sort_search_decimals_and_export(): void
    {
        $retail = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['rh']->id)->sole();
        $retail->update(['manual_price' => 10000]);
        $secondList = $this->lists['rh']->replicate();
        $secondList->code = 'RH_SECOND';
        $secondList->save();
        $higher = $retail->replicate();
        $higher->price_list_id = $secondList->id;
        $higher->manual_price = 30000;
        $higher->save();
        $expected = (float) $retail->fresh()->target_purchase_price;
        $this->assertLessThan(10, $expected);
        // A later cost change must not replace the retail calculation's saved
        // purchase offer/currency or supply the base for the target calculation.
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->sole();
        $cost->update(['purchase_price' => 500, 'purchase_currency_id' => $this->lists['re']->currency_id]);
        $before = $retail->fresh()->getAttributes();
        $page = Livewire::test(PricingProductOverview::class);
        $name = 'overview_'.$this->lists['rh']->id.'_target_purchase_price';
        $second = 'overview_'.$secondList->id.'_target_purchase_price';
        $page->assertTableColumnExists($name)->assertTableColumnExists($second);
        $shown = $page->instance()->getFilteredTableQuery()->where('product_id', $this->product->id)->sole();
        $this->assertEqualsWithDelta($expected, $shown->{$name}, .0000001);
        $this->assertEquals(10, $shown->{$second}); // Never increase the original purchase price.
        $page->sortTable($name, 'asc');
        $this->assertSame($this->product->id, $page->instance()->getFilteredSortedTableQuery()->first()->product_id);
        $page->sortTable($name, 'desc');
        $this->assertSame($this->other->id, $page->instance()->getFilteredSortedTableQuery()->first()->product_id);
        $page->searchTableColumns([$name => number_format($expected, 4, ',', '')])->assertCountTableRecords(1)->assertCanSeeTableRecords([$cost]);
        $page->call('savePricingDecimalPlaces', [$name => 2])->assertHasNoErrors();
        $column = $page->instance()->getTable()->getColumn($name)->record($shown);
        $this->assertTrue($column->isToggleable());
        $this->assertSame(number_format($expected, 2, ',', ' ').' USD', $column->formatState($column->getState()));
        $this->assertSame('danger', $column->getColor($shown->{$name}));
        $higherColumn = $page->instance()->getTable()->getColumn($second)->record($shown);
        $this->assertNull($higherColumn->getColor($shown->{$second}));
        $export = new AdminTableExport($page->instance()->getTableQueryForExport(), [$column],
            $page->instance()->pricingDecimalExportFormats([$column]));
        $this->assertSame([$this->lists['rh']->code.' – Cél beszerzési ár'], $export->headings());
        $this->assertIsFloat($export->map($shown)[0]);
        $this->assertEqualsWithDelta($expected, $export->map($shown)[0], .0000001);
        $this->assertSame(['A' => '#,##0.00'], $export->columnFormats());
        $currencyColumn = $page->instance()->getTable()->getColumn($name.'_currency');
        $this->assertSame(['USD'], (new AdminTableExport($page->instance()->getTableQueryForExport(), [$currencyColumn]))->map($shown));
        $this->assertFalse($currencyColumn->isNumeric());
        $this->assertSame($before, $retail->fresh()->getAttributes());
    }

    public function test_overview_purchase_target_is_color_and_project_scoped_and_preserves_missing_values(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->sole();
        $retail = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['rh']->id)->sole();
        $color = Color::create(['product_id' => $this->product->id, 'code' => 'NV', 'name_hu' => 'NAVY', 'active' => true]);
        $colorCost = $cost->replicate();
        $colorCost->color_id = $color->id;
        $colorCost->save();
        $colorRetail = $retail->replicate();
        $colorRetail->color_id = $color->id;
        $colorRetail->retained_price = 10000;
        $colorRetail->save();
        PricingCalculationRow::where('product_id', $this->other->id)->where('price_list_id', $this->lists['rh']->id)->delete();
        $otherProject = $this->project->replicate();
        $otherProject->save();
        $unrelated = $retail->replicate();
        $unrelated->pricing_project_id = $otherProject->id;
        $unrelated->manual_price = 1;
        $unrelated->save();
        $name = 'overview_'.$this->lists['rh']->id.'_target_purchase_price';
        $page = Livewire::test(PricingProductOverview::class)->call('selectPricingProject', $this->project->id);
        $rows = $page->instance()->getFilteredTableQuery()->get()->keyBy('id');
        $this->assertCount(3, $rows);
        $this->assertEquals(10, $rows[$cost->id]->{$name});
        $this->assertEqualsWithDelta((float) $colorRetail->fresh()->target_purchase_price, $rows[$colorCost->id]->{$name}, .0000001);
        $missing = $rows->firstWhere('product_id', $this->other->id);
        $this->assertNull($missing->{$name});
        $column = $page->instance()->getTable()->getColumn($name);
        $this->assertSame([null], (new AdminTableExport($page->instance()->getTableQueryForExport(), [$column]))->map($missing));
        $retail->update(['purchase_price' => null]);
        $this->assertNull($page->instance()->getFilteredTableQuery()->whereKey($cost->id)->sole()->{$name});
    }

    public function test_workspace_modal_previews_then_one_button_commits_all_prices(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $page = Livewire::test(PricingProductWorkspace::class)->mountTableAction('editProductPricing', $cost);
        $this->assertSame('editProductPricing', $page->instance()->getMountedAction()->getName());
        $this->assertProductPricingModalLayout($page);
        $this->assertNull($page->instance()->pricingEditorError);
        $this->assertCount(6, $page->instance()->pricingEditorPreview['prices']);
        $this->assertDatabaseCount('pricing_calculation_rows', 4);
        $page->callMountedTableAction()->assertHasNoErrors();
        $this->assertSame(6, PricingCalculationRow::where('product_id', $this->product->id)->where('status', 'approved')->count());
    }

    public function test_common_multiselect_filters_apply_brand_catalog_supplier_and_status(): void
    {
        $this->approve();
        $page = Livewire::test(PricingProductOverview::class);
        $costs = PricingCalculationRow::where('price_type', 'cost')->get();
        $selected = $costs->firstWhere('product_id', $this->product->id);
        $other = $costs->firstWhere('product_id', $this->other->id);
        $page->filterTable('common_brand_id', [$this->product->brand_id])->assertCanSeeTableRecords([$selected])->assertCanNotSeeTableRecords([$other]);
        $page->removeTableFilter('common_brand_id')->filterTable('common_catalog_group', ['TEST', 'OTHER'])->assertCanSeeTableRecords($costs);
        $page->filterTable('common_supplier', [$selected->supplier_id])->assertCanSeeTableRecords($costs);
    }

    public function test_read_only_user_cannot_mount_workspace_edit_or_forge_preview(): void
    {
        $user = User::factory()->create();
        foreach (['View:PricingProductWorkspace', 'ViewAny:PricingCalculationRow'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        Livewire::test(PricingProductWorkspace::class)->call('refreshProductPricingPreview')->assertForbidden();
        Livewire::test(PricingProductWorkspace::class)->call('fillForeignRetailManualPrices')->assertForbidden();
    }

    public function test_invalid_preview_keeps_editable_fields_and_last_successful_preview(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $page = Livewire::test(PricingProductWorkspace::class)->mountTableAction('editProductPricing', $cost);
        $preview = $page->instance()->pricingEditorPreview;
        $page->set('pricingEditor.manual.'.$this->lists['oh']->id.'_0', '99999');
        $this->assertNotNull($page->instance()->pricingEditorError);
        $this->assertSame($preview, $page->instance()->pricingEditorPreview);
        $page->set('pricingEditor.manual.'.$this->lists['oh']->id.'_0', '');
        $this->assertNull($page->instance()->pricingEditorError);
        $this->assertDatabaseCount('pricing_calculation_rows', 4);
    }

    public function test_overview_status_and_review_filters_use_all_displayed_price_rows(): void
    {
        $this->approve();
        $costs = PricingCalculationRow::where('price_type', 'cost')->get();
        $selected = $costs->firstWhere('product_id', $this->product->id);
        $other = $costs->firstWhere('product_id', $this->other->id);
        Livewire::test(PricingProductOverview::class)->filterTable('common_status', ['approved'])
            ->assertCanSeeTableRecords([$selected])->assertCanNotSeeTableRecords([$other]);
        PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $this->lists['de']->id)->update(['requires_review' => true]);
        Livewire::test(PricingProductOverview::class)->filterTable('requires_review', true)
            ->assertCanSeeTableRecords([$selected])->assertCanNotSeeTableRecords([$other]);
    }

    public function test_closed_project_rejects_product_editor_writes(): void
    {
        $settings = $this->settings();
        $this->project->update(['status' => 'closed']);
        $this->expectException(DomainException::class);
        app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
    }

    public function test_missing_wholesale_parameter_rolls_back_entire_workflow(): void
    {
        $this->approve();
        PricingParameter::where('parameter_type', 'wholesale_margin')->delete();
        $settings = $this->settings();
        $this->expectException(ValidationException::class);
        app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
    }

    public function test_approved_product_prices_pass_the_actual_publication_validator(): void
    {
        $this->approve();
        $settings = app(ProductPricingService::class)->open($this->project, $this->other);
        app(ProductPricingService::class)->approve($this->project, $this->other, $settings['data'], $settings['fingerprint']);
        $snapshot = app(PricingProjectPublicationService::class)->prepare($this->project);
        $this->assertCount(12, $snapshot['prices']);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_overview_excel_contains_real_numeric_prices_and_configured_decimal_formats(): void
    {
        $this->approve();
        $page = Livewire::test(PricingProductOverview::class);
        $name = 'overview_'.$this->lists['de']->id.'_cost_ratio';
        $page->call('savePricingDecimalPlaces', [$name => 2]);
        $columns = [$page->instance()->getTable()->getColumn('product.model_code'), $page->instance()->getTable()->getColumn($name)];
        $export = new AdminTableExport($page->instance()->getFilteredTableQuery()->where('product_id', $this->product->id), $columns,
            $page->instance()->pricingDecimalExportFormats($columns));
        $previousBinder = Cell::getValueBinder();
        $bytes = \Maatwebsite\Excel\Facades\Excel::raw($export, Excel::XLSX);
        $file = tempnam(sys_get_temp_dir(), 'pricing-overview-test-');
        try {
            file_put_contents($file, $bytes);
            Cell::setValueBinder(new DefaultValueBinder);
            $sheet = IOFactory::load($file)->getActiveSheet();
            $this->assertSame('TEST', $sheet->getCell('A2')->getValue());
            $this->assertSame('n', $sheet->getCell('B2')->getDataType());
            $this->assertSame('#,##0.00', $sheet->getStyle('B2')->getNumberFormat()->getFormatCode());
        } finally {
            Cell::setValueBinder($previousBinder);
            unlink($file);
        }
    }

    public function test_new_permissions_migration_marks_only_open_project_outlets_for_review(): void
    {
        $this->approve();
        $outlet = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'outlet')->firstOrFail();
        $closed = $this->project->replicate();
        $closed->name = 'Lezárt';
        $closed->status = 'closed';
        $closed->save();
        $archived = $outlet->replicate();
        $archived->pricing_project_id = $closed->id;
        $archived->save();
        $migration = require database_path('migrations/2026_10_17_090000_add_product_pricing_page_permissions.php');
        $migration->up();
        $this->assertTrue($outlet->fresh()->requires_review);
        $this->assertFalse($archived->fresh()->requires_review);
        $this->assertDatabaseHas('permissions', ['name' => 'View:PricingProductWorkspace', 'guard_name' => 'web']);
        $this->assertDatabaseHas('permissions', ['name' => 'View:PricingProductOverview', 'guard_name' => 'web']);
    }

    public function test_common_filters_do_not_break_existing_admin_resource_lists(): void
    {
        $tested = 0;
        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $index = $resource::getPages()['index'] ?? null;
            if (! $index) {
                continue;
            }
            Livewire::test($index->getPage())->assertSuccessful();
            $tested++;
        }
        $this->assertGreaterThan(25, $tested);
    }

    public function test_new_page_permissions_are_independent_and_do_not_grant_editing(): void
    {
        $reader = User::factory()->create();
        foreach (['View:PricingProductOverview', 'ViewAny:PricingCalculationRow'] as $permission) {
            $reader->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($reader);
        Livewire::test(PricingProductOverview::class)->assertSuccessful();
        Livewire::test(PricingProductWorkspace::class)->assertForbidden();
    }

    public function test_project_button_calculates_every_level_without_approving_or_publishing(): void
    {
        PricingCalculationRow::query()->delete();
        $parameters = PricingParameter::all()->toArray();
        $result = app(PricingProjectCalculationService::class)->calculate($this->project);
        $this->assertSame(2, $result['products']);
        $this->assertSame(14, $result['prices']);
        $this->assertSame(0, $result['failed']);
        $this->assertDatabaseCount('pricing_calculation_rows', 14);
        $this->assertSame(['calculated'], PricingCalculationRow::query()->distinct()->pluck('status')->all());
        $this->assertSame($parameters, PricingParameter::all()->toArray());
        $this->assertDatabaseCount('price_list_items', 0);
        $rows = PricingCalculationRow::where('product_id', $this->product->id)->get()->keyBy('price_list_id');
        $this->assertSame($rows[$this->lists['re']->id]->id, $rows[$this->lists['we']->id]->source_retail_row_id);
        $this->assertSame($rows[$this->lists['we']->id]->id, $rows[$this->lists['de']->id]->source_wholesale_row_id);
        $this->assertSame(0, app(PricingProjectCalculationService::class)->calculate($this->project)['failed']);
        $this->assertDatabaseCount('pricing_calculation_rows', 14);
    }

    public function test_project_recalculation_retains_manual_prices_but_refreshes_non_manual_outlets_and_propagates_review(): void
    {
        $settings = $this->settings();
        $settings['data']['manual'][$this->lists['re']->id.'_0'] = 80;
        app(ProductPricingService::class)->approve($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $before = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', '!=', 'cost')->get()->keyBy('id');
        PricingParameter::where('parameter_type', 'shipping_cost_percent')->firstOrFail()->update(['value' => 25]);
        $result = app(PricingProjectCalculationService::class)->calculate($this->project);
        $this->assertSame([], $result['errors']);
        foreach ($before as $old) {
            $new = $old->fresh();
            if ($old->price_type === 'outlet' && $old->manual_price === null) {
                $this->assertSame('calculated', $new->status);
                $this->assertNull($new->retained_price);
                $this->assertNull($new->approved_at);
                $this->assertSame($new->calculated_price, $new->final_price);
            } else {
                $this->assertSame($old->status, $new->status);
                $this->assertSame($old->final_price, $new->final_price);
            }
            $this->assertSame($old->manual_price, $new->manual_price);
            $this->assertTrue($new->requires_review, $new->price_type);
        }
        $this->assertDatabaseHas('pricing_calculation_rows', ['product_id' => $this->product->id,
            'price_list_id' => $this->lists['we']->id, 'base_price' => 80, 'final_price' => 32]);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_failed_model_is_rolled_back_logged_and_does_not_block_other_models(): void
    {
        $before = PricingCalculationRow::where('product_id', $this->product->id)->get()->keyBy('id');
        PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => 'wholesale_margin',
            'scope_type' => 'product', 'product_id' => $this->product->id, 'value' => 0, 'active' => true]);
        $result = app(PricingProjectCalculationService::class)->calculate($this->project);
        $this->assertSame(1, $result['products']);
        $this->assertSame(1, $result['failed']);
        $this->assertStringContainsString($this->product->model_code, $result['errors'][0]);
        $this->assertSame(2, PricingCalculationRow::where('product_id', $this->product->id)->count());
        foreach ($before as $row) {
            $this->assertSame($row->final_price, $row->fresh()->final_price);
            $this->assertTrue($row->fresh()->requires_review);
        }
        $this->assertSame(7, PricingCalculationRow::where('product_id', $this->other->id)->count());
        $this->assertDatabaseHas('pricing_calculation_errors', ['run_id' => $result['run_id'], 'product_id' => $this->product->id, 'price_type' => 'project']);
        PricingParameter::where('product_id', $this->product->id)->firstOrFail()->update(['value' => 2.5]);
        $this->assertSame(0, app(PricingProjectCalculationService::class)->calculate($this->project)['failed']);
        $this->assertFalse($before->first()->fresh()->requires_review);
    }

    public function test_missing_rounding_is_a_visible_error_instead_of_silently_omitting_an_enabled_price(): void
    {
        PricingRoundingRule::where('price_list_id', $this->lists['de']->id)->delete();
        $result = app(PricingProjectCalculationService::class)->calculate($this->project);
        $this->assertSame(2, $result['failed']);
        $this->assertSame(0, $result['products']);
        $this->assertDatabaseCount('pricing_calculation_rows', 4);
        $this->assertDatabaseCount('pricing_calculation_errors', 2);
    }

    public function test_ambiguous_foreign_source_requires_selection_and_selected_source_is_used(): void
    {
        $huf = $this->lists['rh']->replicate();
        $huf->code = 'RH2';
        $huf->save();
        $rule = PricingRoundingRule::where('price_list_id', $this->lists['rh']->id)->firstOrFail()->replicate();
        $rule->price_list_id = $huf->id;
        $rule->save();
        $this->assertSame(2, app(PricingProjectCalculationService::class)->calculate($this->project)['failed']);
        $result = app(PricingProjectCalculationService::class)->calculate($this->project, [$this->lists['re']->id => $huf->id]);
        $this->assertSame([], $result['errors']);
        $source = PricingCalculationRow::where('product_id', $this->product->id)->where('price_list_id', $huf->id)->firstOrFail();
        $this->assertDatabaseHas('pricing_calculation_rows', ['product_id' => $this->product->id,
            'price_list_id' => $this->lists['re']->id, 'source_retail_row_id' => $source->id]);
    }

    public function test_navigation_is_available_on_all_pricing_grids_including_cost_and_overview(): void
    {
        $this->approve();
        $pages = [PricingCostCalculations::class => 'cost',
            PricingHufRetailCalculations::class => 'retail',
            PricingForeignRetailCalculations::class => 'retail',
            PricingWholesaleCalculations::class => 'wholesale',
            PricingDistributorCalculations::class => 'wholesale',
            PricingProductOverview::class => 'cost'];
        foreach ($pages as $class => $type) {
            $page = Livewire::test($class);
            if ($class === PricingWholesaleCalculations::class) {
                $page->call('selectWholesaleCurrency', 'EUR');
            }
            $record = $page->instance()->getTable()->getQuery()->where('product_id', $this->product->id)->firstOrFail();
            $column = $page->instance()->getTable()->getColumn('pricing_operations')->record($record);
            $this->assertStringContainsString('Termékenkénti árkezelés', $column->render(), $class);
        }
    }

    public function test_forged_product_project_pair_cannot_open_another_seasons_product(): void
    {
        $season = Season::create(['code' => 'S28', 'name' => 'Másik szezon', 'active' => true]);
        $project = PricingProject::create(['season_id' => $season->id, 'name' => 'Másik', 'status' => 'active', 'active' => true]);
        Livewire::withQueryParams(['project' => $project->id, 'product' => $this->product->id])->test(PricingProductWorkspace::class)->assertNotFound();
    }

    public function test_read_only_user_cannot_invoke_project_wide_calculation(): void
    {
        $reader = User::factory()->create();
        foreach (['View:PricingProject', 'ViewAny:PricingProject', 'ViewAny:PricingCalculationRow'] as $permission) {
            $reader->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($reader);
        Livewire::test(ListPricingProjects::class)
            ->assertTableActionHidden('calculateAllPrices', $this->project);
        $this->expectException(AuthorizationException::class);
        app(PricingProjectCalculationService::class)->calculate($this->project);
    }

    public function test_project_recalculation_rejects_invalid_source_pair_before_writes(): void
    {
        $before = PricingCalculationRow::all()->toArray();
        try {
            app(PricingProjectCalculationService::class)->calculate($this->project, [$this->lists['re']->id => $this->lists['we']->id]);
            $this->fail('Invalid source was accepted.');
        } catch (DomainException) {
            $this->assertSame($before, PricingCalculationRow::all()->toArray());
        }
    }

    public function test_project_calculation_action_is_available_on_list_and_detail_and_hidden_when_closed(): void
    {
        $page = Livewire::test(ListPricingProjects::class);
        $page->assertTableActionVisible('calculateAllPrices', $this->project)
            ->callTableAction('calculateAllPrices', $this->project)->assertHasNoErrors();
        $this->assertDatabaseCount('pricing_calculation_rows', 14);
        Livewire::test(ViewPricingProject::class, ['record' => $this->project->id])
            ->assertActionVisible('calculateAllPrices');
        $this->project->update(['status' => 'closed']);
        Livewire::test(ListPricingProjects::class)
            ->assertTableActionHidden('calculateAllPrices', $this->project);
        $this->expectException(DomainException::class);
        app(PricingProjectCalculationService::class)->calculate($this->project);
    }

    public function test_preview_tables_show_live_cost_and_commercial_multipliers(): void
    {
        $settings = $this->settings();
        $settings['data']['manual'][$this->lists['re']->id.'_0'] = 80;
        $result = app(ProductPricingService::class)->preview($this->project, $this->product, $settings['data'], $settings['fingerprint']);
        $prices = collect($result['prices'])->keyBy('list');
        $this->assertEqualsWithDelta(4.7, $prices['RH']['expected_retail_multiplier'], .000001);
        $this->assertEqualsWithDelta(5.17, $prices['RE']['expected_retail_multiplier'], .000001);
        foreach (['WH', 'WE', 'DE', 'OH'] as $code) {
            $this->assertNull($prices[$code]['expected_retail_multiplier']);
        }
        $this->assertEqualsWithDelta(80 * 400 / 4596.48, $prices['RE']['cost_multiplier'], .00001);
        $this->assertNull($prices['RE']['retail_multiplier']);
        $this->assertEqualsWithDelta(2.5, $prices['WE']['retail_multiplier'], .00001);
        $this->assertEqualsWithDelta(32 / 28.8, $prices['DE']['wholesale_multiplier'], .00001);
        $this->assertEqualsWithDelta(80 / 28.8, $prices['DE']['retail_multiplier'], .00001);
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $page = Livewire::test(PricingProductWorkspace::class)->mountTableAction('editProductPricing', $cost);
        $html = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('product-pricing-tables', $html);
        $this->assertStringContainsString('product-pricing-parameters', $html);
        $this->assertStringContainsString('Bekerülési szorzó', $html);
        $this->assertStringContainsString('Elvárt kisker szorzó', $html);
        $this->assertStringContainsString('Nagyker / adott ár', $html);
    }

    public function test_expected_retail_multiplier_uses_unsaved_parameters_but_not_manual_prices_or_rounding(): void
    {
        $settings = $this->settings();
        $input = $settings['data'];
        $input['parameters']['list_'.$this->lists['rh']->id] = '5';
        $input['parameters']['list_'.$this->lists['re']->id] = '1,2';
        $input['manual'][$this->lists['rh']->id.'_0'] = 19990;
        $input['manual'][$this->lists['re']->id.'_0'] = 80;
        $preview = app(ProductPricingService::class)->preview($this->project, $this->product, $input, $settings['fingerprint']);
        $prices = collect($preview['prices'])->keyBy('list');
        $this->assertEqualsWithDelta(5, $prices['RH']['expected_retail_multiplier'], .000001);
        $this->assertEqualsWithDelta(6, $prices['RE']['expected_retail_multiplier'], .000001);
        $this->assertEquals(80, $prices['RE']['final']);
        $this->assertNotEquals($prices['RE']['expected_retail_multiplier'], $prices['RE']['cost_multiplier']);
        $this->assertSame($settings['fingerprint'], $this->settings()['fingerprint']);
    }

    public function test_legacy_direct_link_opens_selected_product_and_project_but_menus_use_local_actions(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $items = ProductPricingNavigation::items($cost);
        $this->assertCount(1, $items);
        $this->assertSame('productPricing', $items[0]['action']);
        $this->assertArrayNotHasKey('url', $items[0]);
        $otherProject = $this->project->replicate();
        $otherProject->name = 'Másik projekt';
        $otherProject->save();
        Livewire::test(PricingProductWorkspace::class)->call('selectPricingProject', $otherProject->id);
        $page = Livewire::withQueryParams(['project' => $this->project->id, 'product' => $this->product->id])->test(PricingProductWorkspace::class);
        $this->assertSame($this->project->id, $page->instance()->pricingProjectId);
        $this->assertSame(['table' => true, 'recordKey' => (string) $cost->id], $page->instance()->defaultActionContext);
        $page->call('mountAction', 'editProductPricing', [], ['table' => true, 'recordKey' => (string) $cost->id])->assertHasNoErrors();
        $this->assertSame($this->product->id, $page->instance()->pricingEditorProductId);
    }

    public function test_navigation_and_direct_link_do_not_bypass_edit_permissions(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $reader = User::factory()->create();
        foreach (['View:PricingProductWorkspace', 'ViewAny:PricingCalculationRow', 'View:PricingCalculationRow'] as $permission) {
            $reader->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($reader);
        $this->assertSame([], ProductPricingNavigation::items($cost));
        Livewire::withQueryParams(['project' => $this->project->id, 'product' => $this->product->id])->test(PricingProductWorkspace::class)->assertForbidden();
    }

    public function test_each_pricing_list_opens_the_clicked_product_in_place_and_cancel_keeps_list_state(): void
    {
        $this->approve();
        $pages = [PricingCostCalculations::class, PricingHufRetailCalculations::class,
            PricingForeignRetailCalculations::class, PricingWholesaleCalculations::class,
            PricingDistributorCalculations::class, PricingProductOverview::class,
            ListPricingCalculationRows::class];
        foreach ($pages as $class) {
            $page = Livewire::test($class)->filterTable('common_brand_id', [$this->product->brand_id])->sortTable('final_price', 'desc');
            $row = $page->instance()->getTable()->getQuery()->where('product_id', $this->product->id)->firstOrFail();
            $before = $this->pricingListState($page->instance());
            $page->call('mountAction', 'productPricing', ['record_id' => $row->id])->assertActionMounted('productPricing')->assertHasNoErrors();
            $this->assertProductPricingModalLayout($page);
            $this->assertSame($this->product->id, $page->instance()->pricingEditorProductId, $class);
            $this->assertSame($this->project->id, $page->instance()->pricingEditorProjectId, $class);
            $this->assertArrayNotHasKey('redirect', $page->effects);
            $page->call('unmountAction')->assertActionNotMounted('productPricing');
            $this->assertSame($before, $this->pricingListState($page->instance()), $class);
            $this->assertSame([], $page->instance()->pricingEditor);
            $this->assertNull($page->instance()->pricingEditorProductId);
            $this->assertArrayNotHasKey('redirect', $page->effects);
        }
    }

    private function assertProductPricingModalLayout($page): void
    {
        $action = $page->instance()->getMountedAction();
        $this->assertTrue($action->isModalHeaderSticky());
        $this->assertSame('product-pricing-modal', $action->getExtraModalWindowAttributes()['class']);
        $this->assertFalse($action->getModalSubmitAction()->isDisabled());
        // Render the modal in its Livewire context, independently of the page's modal render flag.
        $blade = app(ExtendBlade::class);
        $blade->startLivewireRendering($page->instance());
        try {
            $modalHtml = $action->toModalHtmlable()->toHtml();
        } finally {
            $blade->endLivewireRendering();
        }
        $this->assertStringContainsString('product-pricing-modal', $modalHtml);
        $this->assertStringContainsString('Minden ár mentése és jóváhagyása', $modalHtml);
        $this->assertStringContainsString('Mégse', $modalHtml);

        $html = new \DOMDocument;
        @$html->loadHTML('<?xml encoding="UTF-8">'.$modalHtml);
        $xpath = new \DOMXPath($html);
        $window = "//*[contains(concat(' ', normalize-space(@class), ' '), ' product-pricing-modal ')]";
        $footer = $xpath->query($window."/*[contains(concat(' ', normalize-space(@class), ' '), ' fi-modal-footer ')]");
        $this->assertSame(1, $footer->length);
        $this->assertGreaterThanOrEqual(2, $xpath->query('.//button', $footer->item(0))->length);
    }

    public function test_product_editor_css_keeps_top_actions_above_a_bounded_scrollable_body(): void
    {
        $css = file_get_contents(public_path('css/admin-table-scroll.css'));
        $this->assertMatchesRegularExpression('/\.fi-modal-window\.product-pricing-modal\s*\{[^}]*display:\s*grid;[^}]*grid-template-rows:\s*auto auto minmax\(0, 1fr\);[^}]*max-height:\s*100dvh;[^}]*overflow:\s*hidden;/s', $css);
        $this->assertMatchesRegularExpression('/\.product-pricing-modal\s*>\s*\.fi-modal-footer\s*\{[^}]*grid-row:\s*2;/s', $css);
        $this->assertMatchesRegularExpression('/\.product-pricing-modal\s*>\s*\.fi-modal-content\s*\{[^}]*grid-row:\s*3;[^}]*min-height:\s*0;[^}]*overflow-y:\s*auto;/s', $css);
    }

    public function test_numeric_editor_inputs_update_preview_without_implicit_enter_save(): void
    {
        $row = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'retail')->firstOrFail();
        $page = Livewire::test(PricingHufRetailCalculations::class)
            ->call('mountAction', 'productPricing', ['record_id' => $row->id])->assertActionMounted('productPricing');
        $content = $page->instance()->getMountedAction()->getModalContent()->render();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$content);
        $xpath = new \DOMXPath($document);
        $inputs = $xpath->query('//input[@inputmode="decimal"]');
        $this->assertGreaterThan(3, $inputs->length);
        foreach ($inputs as $input) {
            $this->assertTrue($input->hasAttribute('x-on:keydown.enter.prevent.stop'));
            $this->assertStringStartsWith('pricingEditor.', $input->getAttribute('wire:model.live.debounce.600ms'));
        }

        if (getenv('PRICING_EDITOR_ENTER_QA') === '1') {
            $blade = app(ExtendBlade::class);
            $blade->startLivewireRendering($page->instance());
            try {
                $modal = $page->instance()->getMountedAction()->toModalHtmlable()->toHtml();
            } finally {
                $blade->endLivewireRendering();
            }
            File::ensureDirectoryExists(base_path('.tmp/product-editor-enter-qa'));
            File::put(base_path('.tmp/product-editor-enter-qa/modal.html'), $modal);
            File::put(base_path('.tmp/product-editor-enter-qa/component.html'), $page->html());
            File::put(base_path('.tmp/product-editor-enter-qa/snapshot.json'), json_encode($page->snapshot, JSON_THROW_ON_ERROR));
            File::put(base_path('.tmp/product-editor-enter-qa/page.html'),
                $this->get(PricingHufRetailCalculations::getUrl())->assertOk()->getContent());
        }

        $savedRows = PricingCalculationRow::orderBy('id')->get()->toArray();
        $savedParameters = PricingParameter::orderBy('id')->get()->toArray();
        $page->set('pricingEditor.manual.'.$this->lists['rh']->id.'_0', '19000')->assertHasNoErrors()
            ->assertActionMounted('productPricing');
        $preview = collect($page->instance()->pricingEditorPreview['prices'])->firstWhere('list', 'RH');
        $this->assertEquals(19000, $preview['final']);
        $this->assertSame($savedRows, PricingCalculationRow::orderBy('id')->get()->toArray());
        $this->assertSame($savedParameters, PricingParameter::orderBy('id')->get()->toArray());
        $page->call('unmountAction');
        $this->assertSame($savedRows, PricingCalculationRow::orderBy('id')->get()->toArray());
    }

    public function test_in_place_save_refreshes_prices_without_resetting_filters_pagination_or_columns(): void
    {
        $this->approve();
        $page = Livewire::test(PricingHufRetailCalculations::class)
            ->filterTable('common_brand_id', [$this->product->brand_id])->sortTable('final_price', 'desc');
        $row = $page->instance()->getTable()->getQuery()->where('product_id', $this->product->id)->firstOrFail();
        $page->set('paginators.page', 2);
        $before = $this->pricingListState($page->instance());
        $otherBefore = PricingCalculationRow::where('product_id', $this->other->id)->get()->toArray();
        $page->call('mountAction', 'productPricing', ['record_id' => $row->id])
            ->set('pricingEditor.manual.'.$this->lists['re']->id.'_0', '80')
            ->callMountedAction()->assertHasNoErrors()->assertActionNotMounted('productPricing');
        $this->assertSame($before, $this->pricingListState($page->instance()));
        $this->assertSame($otherBefore, PricingCalculationRow::where('product_id', $this->other->id)->get()->toArray());
        $this->assertArrayNotHasKey('redirect', $page->effects);
        $this->assertDatabaseHas('pricing_calculation_rows', ['product_id' => $this->product->id, 'price_list_id' => $this->lists['re']->id,
            'manual_price' => 80, 'status' => 'modified_approved']);
        $this->assertDatabaseHas('pricing_calculation_rows', ['product_id' => $this->product->id, 'price_list_id' => $this->lists['we']->id, 'final_price' => 32]);
    }

    public function test_general_list_uses_record_project_instead_of_saved_workspace_context(): void
    {
        $otherProject = $this->project->replicate();
        $otherProject->name = 'Másik';
        $otherProject->save();
        Livewire::test(PricingProductWorkspace::class)->call('selectPricingProject', $otherProject->id);
        $row = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $page = Livewire::test(ListPricingCalculationRows::class)
            ->call('mountAction', 'productPricing', ['record_id' => $row->id])->assertActionMounted('productPricing');
        $this->assertSame($this->project->id, $page->instance()->pricingEditorProjectId);
        $this->assertSame($this->product->id, $page->instance()->pricingEditorProductId);
        $page->call('unmountAction');
        $saved = Livewire::test(PricingProductWorkspace::class);
        $this->assertSame($otherProject->id, $saved->instance()->pricingProjectId);
    }

    public function test_overview_adds_new_price_columns_after_in_place_save_without_losing_filters(): void
    {
        $page = Livewire::test(PricingProductOverview::class)->filterTable('common_brand_id', [$this->product->brand_id]);
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $column = 'overview_'.$this->lists['we']->id.'_price';
        $this->assertNull($page->instance()->getTable()->getColumn($column));
        $before = $page->instance()->tableFilters;
        $page->call('mountAction', 'productPricing', ['record_id' => $cost->id])->callMountedAction()->assertHasNoErrors();
        $this->assertNotNull($page->instance()->getTable()->getColumn($column));
        $this->assertSame($before, $page->instance()->tableFilters);
        $this->assertArrayNotHasKey('redirect', $page->effects);
    }

    public function test_general_list_has_lazy_percent_cells_grouped_operations_and_type_specific_details(): void
    {
        $this->approve();
        $class = ListPricingCalculationRows::class;
        $page = Livewire::test($class)->assertDontSee('textInputTableColumn', false);
        $this->assertSame([], $page->instance()->getTable()->getRecordActions());
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $this->assertNull($page->instance()->getTable()->getRecordAction($cost));
        $this->assertNull($page->instance()->getTable()->getRecordUrl($cost));
        foreach (['shipping_cost_percent', 'customs_percent'] as $field) {
            $column = $page->instance()->getTable()->getColumn($field)->record($cost);
            $this->assertInstanceOf(TextColumn::class, $column);
            $this->assertSame('true', $column->getExtraCellAttributes()['data-cost-editable']);
        }
        $this->assertCount(5, $page->instance()->pricingRowOperations($cost));
        foreach (['cost' => 'pricing-detail-table', 'retail' => 'Bekerülési', 'wholesale' => 'pricing-wholesale-details',
            'distributor' => 'pricing-distributor-details', 'outlet' => 'Outlet kalkuláció'] as $type => $expected) {
            $row = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', $type)->firstOrFail();
            $page->call('openCostDetails', $row->id)->assertActionMounted('costDetails');
            $this->assertStringContainsString($expected, $page->instance()->getMountedAction()->getModalContent()->render());
            $page->call('unmountAction');
        }
    }

    public function test_general_inline_percent_waits_for_scope_confirmation_and_can_be_cancelled(): void
    {
        $class = ListPricingCalculationRows::class;
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $before = PricingParameter::all()->toArray();
        $page = Livewire::test($class)->call('startInlineCostPercentParameterAdjustment', $cost->id, 'customs_percent', '15,5')
            ->assertActionMounted('updateCustomsPercent')->assertSchemaStateSet(['value' => '15.5']);
        $this->assertSame($before, PricingParameter::all()->toArray());
        $this->assertSame('12.0000', $cost->fresh()->customs_percent);
        $page->call('unmountAction');
        $this->assertSame($before, PricingParameter::all()->toArray());
        $page->call('startInlineCostPercentParameterAdjustment', $cost->id, 'customs_percent', '15,5')
            ->fillForm(['scope_type' => 'product', 'value' => 15.5])->callMountedAction()->assertHasNoErrors();
        $this->assertDatabaseHas('pricing_parameters', ['product_id' => $this->product->id, 'parameter_type' => 'customs_percent', 'value' => 15.5]);
        $this->assertSame('15.5000', $cost->fresh()->customs_percent);
    }

    public function test_general_list_blocks_percent_writes_on_non_cost_closed_or_read_only_records(): void
    {
        $class = ListPricingCalculationRows::class;
        $retail = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'retail')->firstOrFail();
        Livewire::test($class)->call('startInlineCostPercentParameterAdjustment', $retail->id, 'customs_percent', '9')->assertForbidden();
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $reader = User::factory()->create();
        foreach (['ViewAny:PricingCalculationRow', 'View:PricingCalculationRow'] as $permission) {
            $reader->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($reader);
        $page = Livewire::test($class);
        $this->assertSame([['action' => 'costDetails', 'label' => 'Részletek']], $page->instance()->pricingRowOperations($cost));
        $page->call('openCostDetails', $cost->id)->assertActionMounted('costDetails');
        Livewire::test($class)->call('startInlineCostPercentParameterAdjustment', $cost->id, 'customs_percent', '9')->assertForbidden();
        Livewire::test($class)->call('mountAction', 'productPricing', ['record_id' => $cost->id])->assertActionNotMounted('productPricing');
    }

    public function test_local_product_editor_rejects_cross_project_ids_and_cannot_preview_after_cancel(): void
    {
        $otherProject = $this->project->replicate();
        $otherProject->name = 'Másik';
        $otherProject->save();
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $foreign = $cost->replicate();
        $foreign->pricing_project_id = $otherProject->id;
        $foreign->save();
        $class = PricingCostCalculations::class;
        Livewire::test($class)->call('selectPricingProject', $this->project->id)
            ->call('mountAction', 'productPricing', ['record_id' => $foreign->id])->assertNotFound();
        $page = Livewire::test($class)->call('selectPricingProject', $this->project->id)
            ->call('mountAction', 'productPricing', ['record_id' => $cost->id])->assertActionMounted('productPricing');
        $page->call('unmountAction')->call('refreshProductPricingPreview')->assertForbidden();
    }

    public function test_local_editor_and_generic_inline_edit_cannot_write_after_project_is_closed(): void
    {
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $page = Livewire::test(PricingCostCalculations::class)
            ->call('mountAction', 'productPricing', ['record_id' => $cost->id])->assertActionMounted('productPricing');
        $before = PricingCalculationRow::all()->toArray();
        $this->project->update(['status' => 'closed']);
        $page->call('refreshProductPricingPreview')->assertNotFound();
        $class = ListPricingCalculationRows::class;
        Livewire::test($class)->call('startInlineCostPercentParameterAdjustment', $cost->id, 'customs_percent', '9')->assertForbidden();
        Livewire::test($class)->call('mountAction', 'productPricing', ['record_id' => $cost->id])->assertActionNotMounted('productPricing');
        $this->assertSame($before, PricingCalculationRow::all()->toArray());
    }

    public function test_generic_inline_edit_rejects_invalid_values_without_writing(): void
    {
        $class = ListPricingCalculationRows::class;
        $cost = PricingCalculationRow::where('product_id', $this->product->id)->where('price_type', 'cost')->firstOrFail();
        $before = PricingParameter::all()->toArray();
        foreach (['', '-1', '1e999', '10000', ['value' => 9]] as $value) {
            Livewire::test($class)->call('startInlineCostPercentParameterAdjustment', $cost->id, 'customs_percent', $value)->assertStatus(422);
        }
        $this->assertSame($before, PricingParameter::all()->toArray());
        $this->assertSame('12.0000', $cost->fresh()->customs_percent);
    }

    private function pricingListState($page): array
    {
        return ['filters' => $page->tableFilters, 'search' => $page->tableSearch, 'sort' => $page->tableSort,
            'pagination' => $page->paginators, 'columns' => $page->tableColumns,
            'selected' => $page->selectedTableRecords, 'per_page' => $page->tableRecordsPerPage];
    }
}

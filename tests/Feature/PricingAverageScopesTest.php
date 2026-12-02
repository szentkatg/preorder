<?php

namespace Tests\Feature;

use App\Filament\Pages\PricingHufRetailCalculations;
use App\Models\Currency;
use App\Models\ItemMainGroup;
use App\Models\PriceList;
use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use App\Models\Product;
use App\Models\Season;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PricingAverageScopesTest extends TestCase
{
    use RefreshDatabase;

    private PricingProject $project;

    private PriceList $list;

    private ItemMainGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'active' => true]);
        $this->project = PricingProject::create(['season_id' => $season->id, 'name' => 'Árak', 'status' => 'active']);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $this->list = PriceList::create(['code' => 'RETAIL_HU', 'name' => 'Kisker', 'type' => 'retail', 'currency_id' => $currency->id, 'active' => true]);
        $this->group = ItemMainGroup::create(['code' => 'B10', 'name' => 'Táska', 'active' => true]);
    }

    private function row(float $base, float $price, array $overrides = []): PricingCalculationRow
    {
        $number = Product::count() + 1;
        $product = Product::create(['season_id' => $this->project->season_id, 'item_main_group_id' => $this->group->id,
            'model_code' => 'MODEL'.$number, 'name_hu' => 'Modell '.$number, 'active' => true]);
        $this->project->products()->attach($product);

        return PricingCalculationRow::create(array_replace(['pricing_project_id' => $this->project->id,
            'product_id' => $product->id, 'price_list_id' => $this->list->id, 'currency_id' => $this->list->currency_id,
            'price_type' => 'retail', 'base_price' => $base, 'calculated_price' => $price, 'purchase_price' => 10, 'multiplier' => 4], $overrides));
    }

    public function test_three_scopes_are_weighted_and_keep_project_currency_and_price_list_context(): void
    {
        $first = $this->row(100, 200);
        $second = $this->row(300, 1200);
        $otherList = $this->list->replicate();
        $otherList->code = 'OTHER';
        $otherList->save();
        $this->row(100, 1000, ['price_list_id' => $otherList->id]);
        $otherProject = $this->project->replicate();
        $otherProject->name = 'Másik projekt';
        $otherProject->save();
        $foreign = $this->row(1, 99999, ['pricing_project_id' => $otherProject->id]);
        $page = Livewire::test(PricingHufRetailCalculations::class)->call('selectPricingProject', $this->project->id)
            ->filterTable('price_list_id', $this->list->id);
        $this->assertSame(3.5, $page->instance()->pricingMultiplierAverages['total']['retail']);
        $this->assertSame(3.5, $page->instance()->pricingMultiplierAverages['filtered']['retail']);
        $this->assertNull($page->instance()->pricingMultiplierAverages['selected']['retail']);
        $page->searchTableColumns(['product.model_code' => 'MODEL2']);
        $this->assertSame(3.5, $page->instance()->pricingMultiplierAverages['total']['retail']);
        $this->assertSame(4.0, $page->instance()->pricingMultiplierAverages['filtered']['retail']);
        $page->call('syncPricingAverageSelection', [$first->id, $second->id, $foreign->id], [], false);
        $this->assertSame(4.0, $page->instance()->pricingMultiplierAverages['selected']['retail']);
        $this->assertArrayNotHasKey('html', $page->effects); // Selection updates only header values, never the whole grid.
        $page->assertSee('data-pricing-average-total="Teljes: 3,50"', false);
        $page->call('syncPricingAverageSelection', [], [], false);
        $this->assertNull($page->instance()->pricingMultiplierAverages['selected']['retail']);
    }

    public function test_select_all_exclusions_and_individual_selections_cover_all_filtered_pages(): void
    {
        $first = $this->row(100, 200);
        for ($i = 0; $i < 50; $i++) {
            $last = $this->row(300, 1200);
        }
        $page = Livewire::test(PricingHufRetailCalculations::class)->set('tableRecordsPerPage', 50);
        $this->assertSame(50, $page->instance()->getTableRecords()->count());
        $page->call('syncPricingAverageSelection', [], [$first->id], true);
        $this->assertSame(4.0, $page->instance()->pricingMultiplierAverages['selected']['retail']);
        $page->call('syncPricingAverageSelection', [$first->id, $last->id], [], false);
        $this->assertSame(3.5, $page->instance()->pricingMultiplierAverages['selected']['retail']);
        $this->assertEqualsWithDelta((200 + 50 * 1200) / (100 + 50 * 300), $page->instance()->pricingMultiplierAverages['filtered']['retail'], .0000001);
        $page->searchTableColumns(['product.model_code' => 'NOT-FOUND']);
        $this->assertNull($page->instance()->pricingMultiplierAverages['filtered']['retail']);
        $this->assertNull($page->instance()->pricingMultiplierAverages['selected']['retail']);
        $this->assertNotNull($page->instance()->pricingMultiplierAverages['total']['retail']);
    }

    public function test_selection_averages_use_a_bounded_number_of_aggregate_queries_and_validate_ids(): void
    {
        $first = $this->row(100, 200);
        $this->row(300, 1200);
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $instance = $page->instance();
        $instance->pricingAverageSelectedIds = [$first->id];
        unset($instance->pricingMultiplierAverages);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $averages = $instance->pricingMultiplierAverages;
            $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'pricing_average_inputs'));
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(3, $queries);
        $this->assertSame(2.0, $averages['selected']['retail']);
        $page->call('syncPricingAverageSelection', ['invalid'], [], false)->assertHasErrors();
    }

    public function test_selection_cannot_bypass_page_access(): void
    {
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $this->actingAs(User::factory()->create());
        $page->call('syncPricingAverageSelection', [], [], true)->assertForbidden();
    }

    public function test_average_sync_never_changes_filament_bulk_action_selection(): void
    {
        $first = $this->row(100, 200);
        $second = $this->row(300, 1200);
        $page = Livewire::test(PricingHufRetailCalculations::class)->set('selectedTableRecords', [(string) $first->id])
            ->call('syncPricingAverageSelection', [(string) $second->id], [], true)
            ->assertSet('selectedTableRecords', [(string) $first->id])->assertSet('isTrackingDeselectedTableRecords', false);
        $page->call('selectPricingProject', $this->project->id);
        $this->assertSame([], $page->instance()->pricingAverageSelectedIds);
        $this->assertFalse($page->instance()->pricingAverageSelectAll);
    }

    public function test_rounding_only_target_matches_sort_search_sql_and_never_raises_the_original_offer(): void
    {
        $row = $this->row(100, 199, ['multiplier' => 2]);
        $this->assertSame('9.9500', $row->target_purchase_price);
        $this->assertTrue($row->needsPurchasePriceNegotiation());
        $sqlValue = PricingCalculationRow::whereKey($row->id)->selectRaw(PricingCalculationRow::targetPurchasePriceSql().' AS target')->sole()->target;
        $this->assertEqualsWithDelta(9.95, $sqlValue, .0000001);
        $row->update(['calculated_price' => 201]);
        $this->assertSame('10.0000', $row->fresh()->target_purchase_price);
        $this->assertFalse($row->fresh()->needsPurchasePriceNegotiation());
    }

    public function test_average_header_fixture_renders_all_three_scopes(): void
    {
        $one = $this->row(100, 200);
        $two = $this->row(300, 1200);
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $page->assertSee('data-pricing-average-total="Teljes: 3,50"', false)
            ->assertSee('data-pricing-average-filtered="Szűrt: 3,50"', false)
            ->assertSee('data-pricing-average-selected="Kijelölt: -"', false);
        if (getenv('PRICING_AVERAGE_CAPTURE') === '1') {
            $columns = $page->instance()->getDefaultTableColumnState();
            foreach ($columns as &$column) {
                $column['isToggled'] = in_array($column['name'], ['product.model_code', 'product.itemMainGroup.code', 'base_price', 'multiplier',
                    'calculated_price', 'final_price', 'target_purchase_price', 'pricing_operations'], true);
            }
            unset($column);
            $page->call('applyTableColumnManager', $columns);
            // Reproduce a persisted nested search, as in the reported HAR.
            $page->searchTableColumns(['product.itemMainGroup.code' => 'B']);
            File::ensureDirectoryExists(base_path('.tmp/pricing-average-qa'));
            $response = $this->get(PricingHufRetailCalculations::getUrl())->assertOk();
            File::put(base_path('.tmp/pricing-average-qa/workbench.html'), $response->getContent());
            File::put(base_path('.tmp/pricing-average-qa/inputs.json'), json_encode([
                $one->id => ['base' => 100, 'price' => 200], $two->id => ['base' => 300, 'price' => 1200],
            ], JSON_THROW_ON_ERROR));
        }
    }
}

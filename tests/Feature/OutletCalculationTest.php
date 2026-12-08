<?php

namespace Tests\Feature;

use App\Exports\AdminTableExport;
use App\Filament\Pages\PricingForeignRetailCalculations;
use App\Filament\Pages\PricingHufRetailCalculations;
use App\Filament\Pages\PricingWholesaleCalculations;
use App\Filament\Resources\PriceLists\Pages\CreatePriceList;
use App\Filament\Resources\PricingCalculationRows\Pages\EditPricingCalculationRow;
use App\Filament\Resources\PricingParameters\Pages\CreatePricingParameter;
use App\Filament\Support\OutletColumns;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\ItemMainGroup;
use App\Models\PriceList;
use App\Models\PricingCalculationRow;
use App\Models\PricingParameter;
use App\Models\PricingProject;
use App\Models\PricingRoundingRule;
use App\Models\Product;
use App\Models\Season;
use App\Models\User;
use App\Services\Pricing\ForeignRetailCalculationService;
use App\Services\Pricing\HufRetailCalculationService;
use App\Services\Pricing\OutletCalculationService;
use App\Services\Pricing\OutletComparison;
use App\Services\Pricing\OutletPriceReviewService;
use App\Services\Pricing\RetailOutletReviewService;
use App\Services\Pricing\RetailPriceReviewService;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OutletCalculationTest extends TestCase
{
    use RefreshDatabase;

    private PricingProject $project;

    private PriceList $retail;

    private PriceList $outlet;

    private PricingParameter $discount;

    private PricingRoundingRule $rounding;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $season = Season::create(['code' => 'W27', 'name' => '2027 tél', 'active' => true]);
        $group = ItemMainGroup::create(['code' => 'BAG', 'name' => 'Táska', 'active' => true]);
        $product = Product::create(['season_id' => $season->id, 'item_main_group_id' => $group->id, 'model_code' => 'BAG27', 'name_hu' => 'BAGW27', 'active' => true]);
        $this->project = PricingProject::create(['season_id' => $season->id, 'name' => '2027 árprojekt', 'status' => 'active', 'active' => true]);
        $this->project->products()->attach($product);
        $huf = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $this->retail = PriceList::create(['code' => 'RETAIL_HU', 'name' => 'Magyar kisker', 'type' => 'retail', 'currency_id' => $huf->id, 'active' => true]);
        $this->outlet = PriceList::create(['code' => 'OUTLET_HUF', 'name' => 'Magyar outlet', 'type' => 'outlet', 'currency_id' => $huf->id, 'source_retail_price_list_id' => $this->retail->id, 'active' => true]);
        PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $product->id, 'currency_id' => $huf->id, 'price_type' => 'cost', 'calculated_price' => 460]);
        PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => 'retail_multiplier', 'scope_type' => 'global', 'value' => 4.7, 'active' => true]);
        $this->discount = PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => 'outlet_discount', 'scope_type' => 'global', 'currency_id' => $huf->id, 'value' => 20, 'active' => true]);
        PricingRoundingRule::create(['pricing_project_id' => $this->project->id, 'name' => 'Kisker', 'price_type' => 'retail', 'price_list_id' => $this->retail->id, 'currency_id' => $huf->id, 'round_to' => 1000, 'mode' => 'nearest', 'adjustment' => -10, 'active' => true]);
        $this->rounding = PricingRoundingRule::create(['pricing_project_id' => $this->project->id, 'name' => 'Outlet', 'price_type' => 'outlet', 'price_list_id' => $this->outlet->id, 'currency_id' => $huf->id, 'round_to' => 100, 'mode' => 'down', 'adjustment' => -10, 'active' => true]);
        app(HufRetailCalculationService::class)->recalculate($this->project, $this->retail);
    }

    private function source(): PricingCalculationRow
    {
        return PricingCalculationRow::where('price_type', 'retail')->where('price_list_id', $this->retail->id)->firstOrFail();
    }

    private function row(): PricingCalculationRow
    {
        return PricingCalculationRow::where('price_type', 'outlet')->where('price_list_id', $this->outlet->id)->firstOrFail();
    }

    private function calculate(): array
    {
        return app(OutletCalculationService::class)->recalculate($this->project, 'HUF');
    }

    public function test_target_tooltips_use_the_unrounded_discount_price_on_both_edit_and_discount_columns(): void
    {
        $this->calculate();
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $source = $page->instance()->getTableRecords()->first();
        foreach (['discount_percent', 'actual_discount', 'manual_price'] as $field) {
            $column = $page->instance()->getTable()->getColumn('outlet_'.$this->outlet->id.'_'.$field)->record($source);
            $this->assertStringContainsString('1 592 HUF', $column->getTooltip());
        }
        $source->final_price = '2490';
        $this->assertStringContainsString('1 992 HUF', OutletColumns::targetPriceTooltip($source, $this->outlet->id));
    }

    public function test_outlet_edit_returns_only_its_source_cells_and_preserves_display_positions_and_selection(): void
    {
        $cost = PricingCalculationRow::where('price_type', 'cost')->firstOrFail();
        $otherCost = $cost->replicate();
        $otherCost->color_id = Color::create(['product_id' => $cost->product_id, 'code' => 'BLUE', 'name_hu' => 'Kék', 'active' => true])->id;
        $otherCost->save();
        app(HufRetailCalculationService::class)->recalculate($this->project, $this->retail);
        $this->calculate();
        $source = $this->source();
        $page = Livewire::test(PricingHufRetailCalculations::class)
            ->sortTable('outlet_'.$this->outlet->id.'_actual_discount', 'asc')->selectTableRecords([$source]);
        $positions = $page->instance()->pricingVisibleRowIds;
        $this->assertCount(2, $positions);
        $page->call('setOutletManualPrice', $source->id, $this->outlet->id, '1890')->assertHasNoErrors();
        $this->assertArrayNotHasKey('html', $page->effects);
        $this->assertSame($positions, $page->instance()->pricingVisibleRowIds);
        $page->assertSet('selectedTableRecords', [(string) $source->id]);
        foreach (array_keys($page->effects['partials']) as $key) {
            $this->assertStringStartsWith('pricing-cell-'.$source->id.'-', $key);
        }
        $html = implode('', $page->effects['partials']);
        $this->assertStringContainsString('1 592 HUF', $html);
        $this->assertStringContainsString('1890', $html);
        $this->assertEquals(1890, $this->row()->final_price);
    }

    public function test_row_warning_includes_outlet_approval_and_clears_after_combined_approval(): void
    {
        $this->calculate();
        app(RetailPriceReviewService::class)->approveCurrentPrice($this->source(), 'approved');
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $record = $page->instance()->getTableRecords()->first();
        $this->assertTrue($page->instance()->getTable()->getRecordClasses($record)['pricing-needs-attention']);

        app(RetailOutletReviewService::class)->approve($this->source(), [$this->outlet->id], 'all', 'approved');
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $record = $page->instance()->getTableRecords()->first();
        $this->assertFalse($page->instance()->getTable()->getRecordClasses($record)['pricing-needs-attention']);
    }

    public function test_outlet_uses_gross_same_currency_retail_and_never_publishes(): void
    {
        $this->assertSame(1, $this->calculate()['created']);
        $row = $this->row();
        $this->assertSame('1990.0000', $row->base_price);
        $this->assertSame('20.000000', $row->outlet_discount_percent);
        $this->assertSame('1592.0000', $row->unrounded_price);
        $this->assertSame('1590.0000', $row->final_price);
        $this->assertTrue($row->outletDiscountIsSufficient());
        $this->assertSame($this->source()->id, $row->source_retail_row_id);
        $this->assertSame(0, $this->calculate()['created']);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_rounding_automatically_stays_below_minimum_and_invalid_manual_price_still_rolls_back_combined_approval(): void
    {
        $this->rounding->update(['mode' => 'nearest', 'adjustment' => 0]);
        $this->assertSame(0, $this->calculate()['below_minimum']);
        $this->assertSame('1500.0000', $this->row()->final_price);
        app(OutletPriceReviewService::class)->setManualPrice($this->row(), 1600);
        $this->assertFalse($this->row()->outletDiscountIsSufficient());
        try {
            app(RetailOutletReviewService::class)->approve($this->source(), [$this->outlet->id], 'all', 'approved');
            $this->fail('Insufficient discount must reject approval.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('minimum', $exception->getMessage());
        }
        $this->assertSame('calculated', $this->source()->status);
        $this->assertSame('calculated', $this->row()->status);
    }

    public function test_manual_price_boundary_and_separate_and_combined_approvals(): void
    {
        $this->calculate();
        $review = app(OutletPriceReviewService::class);
        $review->setManualPrice($this->row(), 1592.0001);
        $this->assertFalse($this->row()->outletDiscountIsSufficient());
        $result = $review->approveCurrentPrices(collect([$this->row()]));
        $this->assertSame(1, $result['skipped']);
        $review->setManualPrice($this->row(), 1592);
        $this->assertTrue($this->row()->outletDiscountIsSufficient());
        $this->assertSame(1, app(RetailOutletReviewService::class)->approve($this->source(), [$this->outlet->id], 'outlet', 'approved'));
        $this->assertSame('calculated', $this->source()->status);
        $this->assertSame('modified_approved', $this->row()->status);
        $this->assertSame(2, app(RetailOutletReviewService::class)->approve($this->source(), [$this->outlet->id], 'all', 'approved'));
        $this->assertSame('approved', $this->source()->status);
    }

    public function test_source_parameter_and_rounding_changes_replace_non_manual_outlets_and_reset_approval(): void
    {
        $this->calculate();
        app(OutletPriceReviewService::class)->approveCurrentPrice($this->row());
        app(RetailPriceReviewService::class)->setManualPrice($this->source(), 1800);
        $this->assertTrue($this->row()->requires_review);
        $this->calculate();
        $this->assertSame('1390.0000', $this->row()->final_price);
        $this->assertSame('1390.0000', $this->row()->calculated_price);
        $this->assertTrue($this->row()->outletDiscountIsSufficient());
        $this->assertFalse($this->row()->requires_review);
        $this->assertNull($this->row()->retained_price);
        $this->assertNull($this->row()->approved_by);
        $this->assertNull($this->row()->approved_at);
        $this->assertNull($this->row()->reviewed_by);
        $this->assertNull($this->row()->reviewed_at);
        $this->assertSame('calculated', $this->row()->status);
        $this->assertArrayNotHasKey('approval', $this->row()->calculation_snapshot);
        app(OutletPriceReviewService::class)->acceptCalculatedPrice($this->row());
        $this->assertFalse($this->row()->requires_review);
        $this->discount->update(['value' => 25]);
        $this->assertTrue($this->row()->requires_review);
        $this->calculate();
        app(OutletPriceReviewService::class)->acceptCalculatedPrice($this->row());
        $this->rounding->update(['adjustment' => -20]);
        $this->assertTrue($this->row()->requires_review);
        $result = $this->calculate();
        $this->assertSame(1, $result['replaced_non_manual']);
        $this->assertSame('1280.0000', $this->row()->final_price);
        $this->assertSame($this->row()->calculated_price, $this->row()->final_price);
        $this->assertEqualsWithDelta((1 - 1280 / 1800) * 100, $this->row()->actual_outlet_discount, .000001);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_unchanged_outlet_recalculation_keeps_existing_approval(): void
    {
        $this->calculate();
        app(OutletPriceReviewService::class)->approveCurrentPrice($this->row());
        $before = $this->row();
        $result = $this->calculate();
        $this->assertSame(0, $result['replaced_non_manual']);
        $after = $this->row();
        $this->assertSame('approved', $after->status);
        $this->assertEquals($before->approved_at, $after->approved_at);
        $this->assertSame($before->calculation_snapshot['approval'], $after->calculation_snapshot['approval']);
        $this->assertSame($before->final_price, $after->final_price);
        $this->assertFalse($after->requires_review);
    }

    public function test_changed_rounding_resets_approval_even_if_the_calculated_amount_stays_the_same(): void
    {
        $this->calculate();
        app(OutletPriceReviewService::class)->approveCurrentPrice($this->row());
        $this->rounding->update(['mode' => 'nearest']);
        $result = $this->calculate();
        $this->assertSame(1, $result['replaced_non_manual']);
        $this->assertSame('1590.0000', $this->row()->final_price);
        $this->assertSame('calculated', $this->row()->status);
        $this->assertNull($this->row()->approved_at);
    }

    public function test_reset_outlet_button_clears_manual_and_retained_values_without_approval_or_other_price_changes(): void
    {
        $this->calculate();
        $review = app(OutletPriceReviewService::class);
        $review->setManualPrice($this->row(), 1500);
        $review->approveCurrentPrice($this->row());
        $this->row()->update(['retained_price' => 1490]);
        $sourceBefore = $this->source()->getAttributes();
        $page = Livewire::test(PricingHufRetailCalculations::class)->assertActionVisible('resetOutletToCalculated');
        $page->mountAction('resetOutletToCalculated')->assertActionMounted('resetOutletToCalculated');
        $this->assertSame('1500.0000', $this->row()->final_price);
        $page->callMountedAction()->assertHasNoErrors();
        $row = $this->row();
        $this->assertSame('1590.0000', $row->final_price);
        $this->assertNull($row->manual_price);
        $this->assertNull($row->retained_price);
        $this->assertSame('calculated', $row->status);
        $this->assertFalse($row->requires_review);
        $this->assertNull($row->approved_at);
        $this->assertNull($row->reviewed_at);
        $this->assertArrayNotHasKey('approval', $row->calculation_snapshot);
        $this->assertSame($sourceBefore, $this->source()->getAttributes());
        $this->assertDatabaseCount('price_list_items', 0);
        $result = $review->resetProjectToCalculated($this->project, 'HUF');
        $this->assertSame(['reset' => 0, 'unchanged' => 1, 'skipped' => 0, 'reasons' => []], $result);
    }

    public function test_reset_outlet_button_is_scoped_to_current_currency_and_project(): void
    {
        [$retail, $outlet] = $this->createCzechOutlet();
        $this->calculate();
        $review = app(OutletPriceReviewService::class);
        $review->setManualPrice($this->row(), 1500);
        $czkRow = PricingCalculationRow::where('price_list_id', $outlet->id)->firstOrFail();
        $review->setManualPrice($czkRow, 90.5);
        $other = PricingProject::create(['season_id' => $this->project->season_id, 'name' => 'Másik projekt', 'status' => 'active', 'active' => true]);
        $otherRow = $this->row()->replicate();
        $otherRow->pricing_project_id = $other->id;
        $otherRow->manual_price = 1400;
        $otherRow->save();
        $page = Livewire::test(PricingForeignRetailCalculations::class)->call('selectPricingProject', $this->project->id)
            ->assertActionHidden('resetOutletToCalculated')->call('selectRetailCurrency', 'CZK')
            ->assertActionVisible('resetOutletToCalculated');
        $page->callAction('resetOutletToCalculated')->assertHasNoErrors();
        $this->assertSame('95.0000', $czkRow->refresh()->final_price);
        $this->assertNull($czkRow->manual_price);
        $this->assertSame('1500.0000', $this->row()->manual_price);
        $this->assertSame('1400.0000', $otherRow->refresh()->manual_price);
        $this->project->update(['status' => 'closed']);
        $page->call('setPricingArchive', true)->assertActionHidden('resetOutletToCalculated');
    }

    public function test_reset_outlet_skips_stale_calculation_without_clearing_manual_price_or_approval(): void
    {
        $this->calculate();
        $review = app(OutletPriceReviewService::class);
        $review->setManualPrice($this->row(), 1500);
        $review->approveCurrentPrice($this->row());
        $this->rounding->update(['adjustment' => -20]);
        $before = $this->row()->getAttributes();
        $result = $review->resetProjectToCalculated($this->project, 'HUF');
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['reset']);
        $this->assertNotEmpty($result['reasons']);
        $this->assertSame($before, $this->row()->getAttributes());
        $this->calculate();
        $this->assertSame(1, $review->resetProjectToCalculated($this->project, 'HUF')['reset']);
        $this->assertSame('1580.0000', $this->row()->final_price);
        $this->assertSame('calculated', $this->row()->status);
        $this->assertNull($this->row()->manual_price);
    }

    public function test_reset_outlet_service_rejects_closed_projects_and_keeps_prices(): void
    {
        $this->calculate();
        $review = app(OutletPriceReviewService::class);
        $review->setManualPrice($this->row(), 1500);
        $this->project->update(['status' => 'closed']);
        try {
            $review->resetProjectToCalculated($this->project, 'HUF');
            $this->fail('A closed project must not be reset.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Lezárt árprojekt', $exception->getMessage());
        }
        $this->assertSame('1500.0000', $this->row()->manual_price);
    }

    public function test_reset_outlet_service_requires_update_permission(): void
    {
        $this->calculate();
        $review = app(OutletPriceReviewService::class);
        $review->setManualPrice($this->row(), 1500);
        $this->actingAs(User::factory()->create());
        try {
            $review->resetProjectToCalculated($this->project, 'HUF');
            $this->fail('A user without update permission must not reset outlet prices.');
        } catch (AuthorizationException $exception) {
            $this->assertTrue(true);
        }
        $this->assertSame('1500.0000', $this->row()->manual_price);
    }

    public function test_manual_outlet_price_survives_rounding_changes_and_is_marked_for_review(): void
    {
        $this->calculate();
        $review = app(OutletPriceReviewService::class);
        $review->setManualPrice($this->row(), 1500);
        $review->approveCurrentPrice($this->row());
        $approval = $this->row()->calculation_snapshot['approval'];
        $this->rounding->update(['adjustment' => -20]);
        $result = $this->calculate();
        $this->assertSame(0, $result['replaced_non_manual']);
        $this->assertSame(1, $result['manual_preserved']);
        $this->assertSame('1580.0000', $this->row()->calculated_price);
        $this->assertSame('1500.0000', $this->row()->manual_price);
        $this->assertSame('1500.0000', $this->row()->final_price);
        $this->assertSame('modified_approved', $this->row()->status);
        $this->assertTrue($this->row()->requires_review);
        $this->assertSame($approval, $this->row()->calculation_snapshot['approval']);
        $this->assertEqualsWithDelta((1 - 1500 / 1990) * 100, $this->row()->actual_outlet_discount, .000001);
    }

    public function test_previously_retained_non_manual_outlet_price_is_replaced_on_recalculation(): void
    {
        $this->calculate();
        app(OutletPriceReviewService::class)->approveCurrentPrice($this->row());
        $this->row()->update(['retained_price' => 1490, 'requires_review' => true]);
        $result = $this->calculate();
        $this->assertSame(1, $result['replaced_non_manual']);
        $this->assertNull($this->row()->retained_price);
        $this->assertNull($this->row()->manual_price);
        $this->assertSame('1590.0000', $this->row()->final_price);
        $this->assertSame('calculated', $this->row()->status);
        $this->assertFalse($this->row()->requires_review);
        $this->assertArrayNotHasKey('approval', $this->row()->calculation_snapshot);
    }

    public function test_czk_rounding_recalculation_updates_final_price_and_discount_on_the_page(): void
    {
        [$retail, $outlet] = $this->createCzechOutlet();
        $row = PricingCalculationRow::where('price_list_id', $outlet->id)->firstOrFail();
        app(OutletPriceReviewService::class)->approveCurrentPrice($row);
        PricingRoundingRule::where('price_list_id', $outlet->id)->firstOrFail()->update(['round_to' => 10, 'adjustment' => -1]);
        $page = Livewire::test(PricingForeignRetailCalculations::class)->call('selectRetailCurrency', 'CZK');
        $page->callAction('calculateOutlet')->assertHasNoErrors();
        $row->refresh();
        $this->assertSame('89.0000', $row->calculated_price);
        $this->assertSame('89.0000', $row->final_price);
        $this->assertSame('calculated', $row->status);
        $this->assertNull($row->retained_price);
        $this->assertEqualsWithDelta((1 - 89 / 136) * 100, $row->actual_outlet_discount, .000001);
        $source = $page->instance()->getTableRecords()->first();
        $final = $page->instance()->getTable()->getColumn('outlet_'.$outlet->id.'_final_price')->record($source);
        $discount = $page->instance()->getTable()->getColumn('outlet_'.$outlet->id.'_actual_discount')->record($source);
        $this->assertEquals(89, $final->getState());
        $this->assertEqualsWithDelta($row->actual_outlet_discount, $discount->getState(), .000001);
        $notice = collect(session('filament.claimed_notifications', []))->last();
        $this->assertStringContainsString('új jóváhagyás szükséges): 1', $notice['body']);
    }

    public function test_invalid_discount_and_missing_rounding_are_logged_without_overwriting_existing_price(): void
    {
        $this->calculate();
        foreach ([-1, 100] as $discount) {
            $this->discount->update(['value' => $discount]);
            $this->assertSame(1, $this->calculate()['skipped']);
            $this->assertSame('1590.0000', $this->row()->final_price);
        }
        $this->discount->update(['value' => 20]);
        $this->rounding->update(['active' => false]);
        $this->assertSame(1, $this->calculate()['skipped']);
        $this->assertDatabaseCount('pricing_calculation_errors', 3);
    }

    public function test_outlet_columns_are_scoped_to_currency_and_not_added_to_wholesale(): void
    {
        $this->calculate();
        $page = Livewire::test(PricingHufRetailCalculations::class)->assertSuccessful()->assertSee('OUTLET_HUF');
        $page->call('setOutletManualPrice', $this->source()->id, $this->outlet->id, '1500,5')->assertSuccessful();
        $this->assertSame('1500.5000', $this->row()->manual_price);
        $this->assertArrayHasKey('outlet_'.$this->outlet->id.'_final_price', $page->instance()->getTable()->getColumns());
        $page->sortTable('outlet_'.$this->outlet->id.'_actual_discount')->assertSuccessful();
        $page->call('openPricingDetails', $this->source()->id)->assertActionMounted('pricingDetails');
        $this->assertStringContainsString('Outlet kalkuláció', $page->instance()->getMountedAction()->getModalContent()->render());
        $foreign = Livewire::test(PricingForeignRetailCalculations::class)->assertSuccessful();
        $this->assertCount(0, $foreign->instance()->outletPriceLists);
        $wholesale = Livewire::test(PricingWholesaleCalculations::class)->assertSuccessful();
        $this->assertCount(0, $wholesale->instance()->outletPriceLists);
    }

    private function createCzechOutlet(): array
    {
        $czk = Currency::create(['code' => 'CZK', 'name' => 'Korona', 'active' => true]);
        ExchangeRate::create(['season_id' => $this->project->season_id, 'currency_id' => $czk->id, 'rate_to_huf' => 16, 'active' => true]);
        $retail = PriceList::create(['code' => 'RETAIL_CZK', 'name' => 'CZ', 'type' => 'retail', 'currency_id' => $czk->id, 'active' => true]);
        $outlet = PriceList::create(['code' => 'OUTLET_CZK', 'name' => 'CZ outlet', 'type' => 'outlet', 'currency_id' => $czk->id, 'source_retail_price_list_id' => $retail->id, 'active' => true]);
        PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => 'country_multiplier', 'scope_type' => 'global', 'value' => 1.1, 'active' => true]);
        PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => 'outlet_discount', 'scope_type' => 'global', 'currency_id' => $czk->id, 'value' => 30, 'active' => true]);
        foreach (['retail', 'outlet'] as $type) {
            $list = $type === 'retail' ? $retail : $outlet;
            PricingRoundingRule::create(['pricing_project_id' => $this->project->id, 'name' => $type, 'price_type' => $type, 'price_list_id' => $list->id, 'currency_id' => $czk->id, 'round_to' => 1, 'mode' => 'down', 'active' => true]);
        }
        app(ForeignRetailCalculationService::class)->recalculate($this->project, $this->retail, $retail);
        $this->assertSame(1, app(OutletCalculationService::class)->recalculate($this->project, 'CZK')['created']);

        return [$retail, $outlet];
    }

    public function test_czk_outlet_uses_czk_retail_and_only_appears_on_czk_tab(): void
    {
        [, $outlet] = $this->createCzechOutlet();
        $row = PricingCalculationRow::where('price_list_id', $outlet->id)->firstOrFail();
        $this->assertSame('136.0000', $row->base_price);
        $this->assertSame('95.0000', $row->final_price);
        $page = Livewire::test(PricingForeignRetailCalculations::class)->assertActionHidden('calculateOutlet')
            ->call('selectRetailCurrency', 'CZK')->assertSuccessful()->assertActionVisible('calculateOutlet');
        $this->assertSame([$outlet->id], $page->instance()->outletPriceLists->modelKeys());
        $this->assertArrayHasKey('outlet_'.$outlet->id.'_final_price', $page->instance()->getTable()->getColumns());
        $column = 'outlet_'.$outlet->id.'_final_price';
        $this->assertArrayHasKey($column, $page->instance()->getTable()->getVisibleColumns());
        $page->assertSee('OUTLET_CZK – Végleges');
        $this->assertArrayNotHasKey('outlet_'.$this->outlet->id.'_final_price', $page->instance()->getTable()->getColumns());
        $page->call('savePricingDecimalPlaces', [$column => 2]);
        foreach (['EUR', 'PLN', 'RON'] as $currency) {
            $page->call('selectRetailCurrency', $currency)->assertSuccessful()->assertActionHidden('calculateOutlet');
            $this->assertCount(0, $page->instance()->outletPriceLists);
            $this->assertArrayNotHasKey($column, $page->instance()->getTable()->getVisibleColumns());
        }
        $page->call('savePricingDecimalPlaces', ['final_price' => 1])->call('selectRetailCurrency', 'CZK');
        $this->assertSame(2, $page->instance()->pricingDecimalPlacesFor($column));
        $reopened = Livewire::test(PricingForeignRetailCalculations::class);
        $this->assertSame(2, $reopened->instance()->pricingDecimalPlacesFor($column));
        $this->assertArrayHasKey($column, $reopened->instance()->getTable()->getVisibleColumns());
        $reopened->assertSee('OUTLET_CZK – Végleges')->assertActionVisible('calculateOutlet');
    }

    public function test_czk_outlet_columns_preserve_custom_column_layout_on_reload(): void
    {
        [, $outlet] = $this->createCzechOutlet();
        $page = Livewire::test(PricingForeignRetailCalculations::class)->call('selectRetailCurrency', 'CZK');
        $hiddenColumn = 'outlet_'.$outlet->id.'_calculated_price';
        $finalColumn = 'outlet_'.$outlet->id.'_final_price';
        $columns = array_reverse($page->instance()->tableColumns);
        foreach ($columns as &$column) {
            if ($column['name'] === $hiddenColumn) {
                $column['isToggled'] = false;
            }
        }
        unset($column);
        $page->call('applyTableColumnManager', $columns, true)->assertHasNoErrors();
        $reopened = Livewire::test(PricingForeignRetailCalculations::class)->assertSuccessful();
        $visible = $reopened->instance()->getTable()->getVisibleColumns();
        $this->assertArrayNotHasKey($hiddenColumn, $visible);
        $this->assertArrayHasKey($finalColumn, $visible);
        $this->assertSame(array_column($columns, 'name'), array_column($reopened->instance()->tableColumns, 'name'));
        $this->assertSame('Kalkulált kisker CZK', $visible['calculated_price']->getLabel());
    }

    public function test_czk_outlet_columns_follow_project_selection_without_reloading_the_page(): void
    {
        [, $outlet] = $this->createCzechOutlet();
        $other = PricingProject::create(['season_id' => $this->project->season_id, 'name' => 'Másik projekt', 'status' => 'active', 'active' => true]);
        $column = 'outlet_'.$outlet->id.'_final_price';
        $page = Livewire::test(PricingForeignRetailCalculations::class)->call('selectRetailCurrency', 'CZK');
        $this->assertArrayNotHasKey($column, $page->instance()->getTable()->getVisibleColumns());
        $page->assertActionHidden('calculateOutlet');
        $page->call('selectPricingProject', $this->project->id)->assertSuccessful()->assertActionVisible('calculateOutlet');
        $this->assertArrayHasKey($column, $page->instance()->getTable()->getVisibleColumns());
        $page->call('selectPricingProject', $other->id)->assertSuccessful()->assertActionHidden('calculateOutlet');
        $this->assertArrayNotHasKey($column, $page->instance()->getTable()->getVisibleColumns());
        $page->call('selectPricingProject', $this->project->id)->assertSuccessful();
        $this->assertArrayHasKey($column, $page->instance()->getTable()->getVisibleColumns());
    }

    public function test_czk_outlet_supports_recalculation_manual_edit_approval_search_and_numeric_export(): void
    {
        [$retail, $outlet] = $this->createCzechOutlet();
        $this->calculate();
        $hufOutletPrice = $this->row()->final_price;
        $source = PricingCalculationRow::where('price_list_id', $retail->id)->firstOrFail();
        $row = PricingCalculationRow::where('price_list_id', $outlet->id)->firstOrFail();
        $page = Livewire::test(PricingForeignRetailCalculations::class)->call('selectRetailCurrency', 'CZK');
        $page->callAction('calculateOutlet')->assertHasNoErrors();
        foreach (['discount_percent', 'actual_discount', 'calculated_price', 'manual_price', 'final_price', 'requires_review', 'status'] as $field) {
            $this->assertArrayHasKey('outlet_'.$outlet->id.'_'.$field, $page->instance()->getTable()->getVisibleColumns());
        }
        $page->call('setOutletManualPrice', $source->id, $outlet->id, '90,5')->assertHasNoErrors();
        $this->assertSame('90.5000', $row->refresh()->manual_price);
        $this->assertSame('90.5000', $row->final_price);
        $page->callAction('pricingOutletApprove', ['approval_status' => 'approved'], ['record_id' => $source->id])->assertHasNoErrors();
        $this->assertSame('modified_approved', $row->refresh()->status);
        $page->callTableBulkAction('approveAllPricesBulk', [$source], ['approval_status' => 'approved'])->assertHasNoErrors();
        $this->assertSame('approved', $source->refresh()->status);
        $column = 'outlet_'.$outlet->id.'_final_price';
        $page->sortTable($column)->searchTableColumns([$column => '90,5'])->assertCanSeeTableRecords([$source]);
        $export = new AdminTableExport($page->instance()->getFilteredTableQuery(), [$page->instance()->getTable()->getColumn($column)]);
        $this->assertSame([90.5], $export->map($source->unsetRelation('outletRows')));
        $page->searchTableColumns([$column => '9999'])->assertCanNotSeeTableRecords([$source]);
        $this->assertSame($hufOutletPrice, $this->row()->final_price);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_unconfigured_currency_and_closed_project_cannot_be_calculated(): void
    {
        $this->project->update(['status' => 'closed']);
        $this->expectException(DomainException::class);
        $this->calculate();
    }

    public function test_forged_outlet_list_cannot_be_edited(): void
    {
        $this->calculate();
        Livewire::test(PricingHufRetailCalculations::class)->call('setOutletManualPrice', $this->source()->id, $this->retail->id, 10)->assertStatus(422);
        $this->assertNull($this->row()->manual_price);
    }

    public function test_row_menu_and_bulk_actions_approve_outlet_independently_or_together(): void
    {
        $this->calculate();
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $actions = array_column($page->instance()->pricingRowOperations($this->source()), 'action');
        $this->assertContains('pricingOutletApprove', $actions);
        $this->assertContains('pricingAllApprove', $actions);
        $page->callAction('pricingOutletApprove', ['approval_status' => 'approved'], ['record_id' => $this->source()->id])->assertHasNoErrors();
        $this->assertSame('approved', $this->row()->status);
        $this->assertSame('calculated', $this->source()->status);
        $page->callTableBulkAction('approveAllPricesBulk', [$this->source()], ['approval_status' => 'approved'])->assertHasNoErrors();
        $this->assertSame('approved', $this->source()->status);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_all_price_bulk_approval_skips_invalid_group_without_partial_approval(): void
    {
        $this->calculate();
        app(OutletPriceReviewService::class)->setManualPrice($this->row(), 1700);
        Livewire::test(PricingHufRetailCalculations::class)
            ->callTableBulkAction('approveAllPricesBulk', [$this->source()], ['approval_status' => 'approved'])->assertHasNoErrors();
        $this->assertSame('calculated', $this->source()->status);
        $this->assertSame('calculated', $this->row()->status);
        $notice = collect(session('filament.claimed_notifications', []))->last();
        $this->assertStringContainsString('Kihagyott terméksorok: 1', $notice['body']);
    }

    public function test_outlet_columns_support_numeric_excel_sorting_searching_and_decimal_preferences(): void
    {
        $this->calculate();
        $page = Livewire::test(PricingHufRetailCalculations::class);
        $name = 'outlet_'.$this->outlet->id.'_final_price';
        $columns = $page->instance()->getTable()->getColumns();
        $export = new AdminTableExport($page->instance()->getFilteredTableQuery(), [$columns[$name]]);
        $this->assertSame([1590.0], $export->map($this->source()));
        $value = PricingCalculationRow::whereKey($this->source()->id)->selectRaw(OutletComparison::sql('outlet_'.$this->outlet->id.'_actual_discount').' AS discount')->value('discount');
        $this->assertEqualsWithDelta($this->row()->actual_outlet_discount, $value, 0.00001);
        $page->searchTableColumns([$name => '1590'])->assertCanSeeTableRecords([$this->source()]);
        $page->searchTableColumns([$name => '9999'])->assertCanNotSeeTableRecords([$this->source()]);
        $page->call('savePricingDecimalPlaces', [$name => 2])->assertHasNoErrors();
        $this->assertSame(2, $page->instance()->pricingDecimalPlacesFor($name));
    }

    public function test_readonly_user_cannot_forge_outlet_edit_approval_or_recalculation(): void
    {
        $this->calculate();
        $reader = User::factory()->create();
        $reader->givePermissionTo(array_map(fn ($name) => Permission::findOrCreate($name, 'web'), [
            'View:PricingHufRetailCalculations', 'ViewAny:PricingCalculationRow', 'View:PricingCalculationRow',
        ]));
        $this->actingAs($reader);
        $page = Livewire::test(PricingHufRetailCalculations::class)->assertSuccessful();
        $page->assertActionHidden('resetOutletToCalculated')
            ->mountAction('resetOutletToCalculated')->assertActionNotMounted();
        $this->assertSame([['action' => 'pricingDetails', 'label' => 'Részletek']], $page->instance()->pricingRowOperations($this->source()));
        $column = $page->instance()->getTable()->getColumn('outlet_'.$this->outlet->id.'_manual_price')->record($this->source());
        $this->assertSame('false', $column->getExtraCellAttributes()['data-pricing-editable']);
        $page->call('setOutletManualPrice', $this->source()->id, $this->outlet->id, 1000)->assertForbidden();
        Livewire::test(PricingHufRetailCalculations::class)->mountAction('pricingAllApprove', ['record_id' => $this->source()->id])->assertActionNotMounted();
        $this->expectException(AuthorizationException::class);
        $this->calculate();
    }

    public function test_generic_editor_cannot_bypass_outlet_minimum_or_approval(): void
    {
        $this->calculate();
        Livewire::test(EditPricingCalculationRow::class, ['record' => $this->row()->id])
            ->fillForm(['manual_price' => 1900, 'status' => 'approved', 'requires_review' => false])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull($this->row()->manual_price);
        $this->assertSame('calculated', $this->row()->status);
    }

    public function test_outlet_configuration_is_list_specific_and_validates_same_currency_source(): void
    {
        $second = PriceList::create(['code' => 'OUTLET_SECOND', 'name' => 'Második', 'type' => 'outlet', 'currency_id' => $this->retail->currency_id, 'source_retail_price_list_id' => $this->retail->id, 'active' => true]);
        $this->discount->update(['price_list_id' => $this->outlet->id]);
        $this->assertSame([$this->outlet->id], app(OutletCalculationService::class)->lists($this->project, 'HUF')->modelKeys());
        $czk = Currency::create(['code' => 'CZK', 'name' => 'Korona', 'active' => true]);
        $this->expectException(ValidationException::class);
        $second->update(['currency_id' => $czk->id]);
    }

    public function test_outlet_list_can_be_created_in_admin_and_requires_matching_source(): void
    {
        Livewire::test(CreatePriceList::class)
            ->fillForm(['code' => 'OUTLET_UI', 'name' => 'Teszt outlet', 'type' => 'outlet', 'currency_id' => $this->retail->currency_id,
                'source_retail_price_list_id' => $this->retail->id, 'active' => true])
            ->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('price_lists', ['code' => 'OUTLET_UI', 'type' => 'outlet', 'source_retail_price_list_id' => $this->retail->id]);
        Livewire::test(CreatePriceList::class)
            ->fillForm(['code' => 'OUTLET_INVALID', 'name' => 'Érvénytelen', 'type' => 'outlet', 'currency_id' => $this->retail->currency_id,
                'source_retail_price_list_id' => $this->outlet->id, 'active' => true])
            ->call('create')->assertHasFormErrors(['source_retail_price_list_id']);
        $this->assertDatabaseMissing('price_lists', ['code' => 'OUTLET_INVALID']);
    }

    public function test_outlet_parameter_admin_form_validates_minimum_discount_and_currency(): void
    {
        Livewire::test(CreatePricingParameter::class)
            ->fillForm(['pricing_project_id' => $this->project->id, 'parameter_type' => 'outlet_discount', 'scope_type' => 'global', 'currency_id' => null, 'value' => 100, 'active' => true])
            ->call('create')->assertHasFormErrors(['currency_id', 'value']);
    }

    public function test_a_changed_parameter_cannot_be_approved_until_recalculated(): void
    {
        $this->calculate();
        $this->discount->update(['value' => 30]);
        $this->expectException(DomainException::class);
        app(OutletPriceReviewService::class)->approveCurrentPrice($this->row());
    }
}

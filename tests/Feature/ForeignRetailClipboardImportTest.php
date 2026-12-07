<?php

namespace Tests\Feature;

use App\Filament\Pages\PricingForeignRetailCalculations;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\ItemMainGroup;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\PricingCalculationRow;
use App\Models\PricingParameter;
use App\Models\PricingProject;
use App\Models\PricingRoundingRule;
use App\Models\Product;
use App\Models\Season;
use App\Models\User;
use App\Services\Pricing\ForeignRetailCalculationService;
use App\Services\Pricing\HufRetailCalculationService;
use App\Services\Pricing\RetailClipboardImportService;
use App\Services\Pricing\RetailPriceReviewService;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ForeignRetailClipboardImportTest extends TestCase
{
    use RefreshDatabase;

    private PricingProject $project;

    private PriceList $hufList;

    private PriceList $list;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'active' => true]);
        $huf = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $group = ItemMainGroup::create(['code' => 'BAG', 'name' => 'Táska', 'active' => true]);
        $this->project = PricingProject::create(['season_id' => $season->id, 'name' => 'Téli árprojekt', 'status' => 'active', 'active' => true]);
        $this->product = Product::create(['season_id' => $season->id, 'item_main_group_id' => $group->id,
            'model_code' => 'B10024W27', 'name_hu' => 'Teszt', 'active' => true]);
        $this->project->products()->attach($this->product);
        $this->hufList = PriceList::create(['code' => 'Retail_HU', 'name' => 'HUF', 'type' => 'retail', 'currency_id' => $huf->id, 'active' => true]);
        PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $this->product->id,
            'price_type' => 'cost', 'currency_id' => $huf->id, 'calculated_price' => 460]);
        PricingParameter::create(['pricing_project_id' => $this->project->id, 'parameter_type' => 'retail_multiplier', 'scope_type' => 'global', 'value' => 4.7, 'active' => true]);
        PricingRoundingRule::create(['pricing_project_id' => $this->project->id, 'name' => 'HUF', 'price_type' => 'retail', 'round_to' => 1000, 'mode' => 'nearest', 'adjustment' => -10, 'active' => true]);
        app(HufRetailCalculationService::class)->recalculate($this->project, $this->hufList);
        $this->list = $this->makeList('EUR');
    }

    private function makeList(string $code, ?string $listCode = null): PriceList
    {
        $currency = Currency::firstOrCreate(['code' => $code], ['name' => $code, 'active' => true]);
        $list = PriceList::create(['code' => $listCode ?? 'Retail_'.$code, 'name' => $code, 'type' => 'retail', 'currency_id' => $currency->id, 'active' => true]);
        ExchangeRate::firstOrCreate(['season_id' => $this->project->season_id, 'currency_id' => $currency->id], ['rate_to_huf' => 400, 'active' => true]);
        PricingParameter::create(['pricing_project_id' => $this->project->id, 'price_list_id' => $list->id, 'currency_id' => $currency->id,
            'parameter_type' => 'country_multiplier', 'scope_type' => 'global', 'value' => 1.1, 'active' => true]);
        PricingRoundingRule::create(['pricing_project_id' => $this->project->id, 'name' => $code, 'price_list_id' => $list->id, 'currency_id' => $currency->id,
            'price_type' => 'retail', 'round_to' => 1, 'mode' => 'nearest', 'adjustment' => -0.05, 'active' => true]);
        app(ForeignRetailCalculationService::class)->recalculate($this->project, $this->hufList, $list);

        return $list;
    }

    private function row(?PriceList $list = null): PricingCalculationRow
    {
        return PricingCalculationRow::where('price_list_id', ($list ?? $this->list)->id)->where('price_type', 'retail')->where('color_key', 0)->firstOrFail();
    }

    private function import(string $text, ?PriceList $list = null, ?string $currency = null): array
    {
        $list ??= $this->list;

        return app(RetailClipboardImportService::class)->import($this->project, $list, $text, $currency ?? $list->currency->code);
    }

    public static function currencies(): array
    {
        return [['EUR', '29,95 €'], ['CZK', '1 299,50 Kč'], ['RON', '129.95 lei'], ['PLN', '129,95 zł']];
    }

    #[DataProvider('currencies')]
    public function test_each_currency_accepts_its_prices_and_reports_normalized_codes(string $currency, string $price): void
    {
        $list = $currency === 'EUR' ? $this->list : $this->makeList($currency);
        $result = $this->import("Modellkód\tKisker ár $currency\n b\u{2011}10 024 W27\t$price\n\nMISSING\t10", $list);
        $this->assertSame(1, $result['updated_rows']);
        $this->assertSame(1, $result['not_found']);
        $this->assertSame($currency, $result['currency']);
        $this->assertSame([2, 4], array_column($result['entries'], 'line'));
        $this->assertSame('B10024W27', $result['entries'][0]['model_code']);
        $this->assertSame($result['entries'][0]['price'], $this->row($list)->manual_price);
        $this->assertSame('calculated', $this->row($list)->status);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertNull($this->row($this->hufList)->manual_price);
    }

    public function test_only_selected_list_project_and_currency_change_and_dependents_require_review(): void
    {
        $otherList = $this->makeList('EUR', 'Retail_SK');
        $czk = $this->makeList('CZK');
        $otherProject = $this->project->replicate();
        $otherProject->name = 'Másik projekt';
        $otherProject->save();
        $otherRow = $this->row()->replicate();
        $otherRow->pricing_project_id = $otherProject->id;
        $otherRow->save();
        $dependents = collect(['wholesale', 'outlet'])->map(fn ($type) => PricingCalculationRow::create([
            'pricing_project_id' => $this->project->id, 'product_id' => $this->product->id, 'price_type' => $type,
            'price_list_id' => $this->list->id, 'currency_id' => $this->list->currency_id,
            'source_retail_row_id' => $this->row()->id, 'calculated_price' => 3, 'requires_review' => false,
        ]));
        $this->assertSame(1, $this->import("B10024W27\t29.95")['updated_rows']);
        foreach ([$this->row($otherList), $this->row($czk), $otherRow->fresh(), $this->row($this->hufList)] as $row) {
            $this->assertNull($row->manual_price);
            $this->assertFalse($row->requires_review);
        }
        foreach ($dependents as $row) {
            $this->assertTrue($row->fresh()->requires_review);
            $this->assertSame('3.0000', $row->fresh()->final_price);
        }
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_equal_final_and_calculated_or_unchanged_manual_prices_preserve_approvals(): void
    {
        $review = app(RetailPriceReviewService::class);
        $review->approveCurrentPrice($this->row());
        $before = $this->row()->getAttributes();
        $this->assertSame('equal', $this->import("B10024W27\t".$this->row()->calculated_price)['entries'][0]['status']);
        $this->assertSame($before, $this->row()->getAttributes());
        $review->setManualPrice($this->row(), '29.95');
        $review->approveCurrentPrice($this->row());
        $before = $this->row()->getAttributes();
        $this->assertSame('unchanged', $this->import("B10024W27\t29,95")['entries'][0]['status']);
        $this->assertSame($before, $this->row()->getAttributes());
    }

    #[DataProvider('currencies')]
    public function test_each_currency_restores_calculated_price_without_approval_or_publishing(string $currency, string $price): void
    {
        $list = $currency === 'EUR' ? $this->list : $this->makeList($currency);
        $review = app(RetailPriceReviewService::class);
        $row = $this->row($list);
        $review->setManualPrice($row, '29.95');
        $review->approveCurrentPrice($row);
        $row->refresh()->update(['manual_price' => null, 'retained_price' => 29.95, 'requires_review' => true]);
        $published = PriceListItem::create(['price_list_id' => $list->id, 'product_id' => $this->product->id,
            'season_id' => $this->project->season_id, 'net_price' => 29.95]);
        $publishedBefore = $published->fresh()->getAttributes();
        $dependent = PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $this->product->id,
            'price_list_id' => $list->id, 'price_type' => 'wholesale', 'currency_id' => $list->currency_id,
            'source_retail_row_id' => $row->id, 'calculated_price' => 15, 'requires_review' => false]);
        $result = $this->import("B10024W27\t".$row->calculated_price, $list);
        $this->assertSame(1, $result['updated_rows']);
        $this->assertSame(1, $result['restored_rows']);
        $this->assertSame(0, $result['equal']);
        $row->refresh();
        $this->assertSame($row->calculated_price, $row->final_price);
        $this->assertNull($row->manual_price);
        $this->assertNull($row->retained_price);
        $this->assertSame('calculated', $row->status);
        $this->assertNull($row->approved_by);
        $this->assertNull($row->approved_at);
        $this->assertArrayNotHasKey('approval', $row->calculation_snapshot);
        $this->assertTrue($dependent->fresh()->requires_review);
        $this->assertSame($publishedBefore, $published->fresh()->getAttributes());
        $this->assertNull($this->row($this->hufList)->manual_price);
    }

    public function test_pln_269_99_replaces_retained_299_99_without_setting_manual_price(): void
    {
        $review = app(RetailPriceReviewService::class);
        $review->setManualPrice($this->row($this->hufList), '21990');
        $list = $this->makeList('PLN');
        ExchangeRate::where('currency_id', $list->currency_id)->update(['rate_to_huf' => 84]);
        PricingParameter::where('price_list_id', $list->id)->update(['value' => 1.13]);
        PricingRoundingRule::where('price_list_id', $list->id)->update(['round_to' => 10, 'adjustment' => -0.01]);
        app(ForeignRetailCalculationService::class)->recalculate($this->project, $this->hufList, $list);
        $row = $this->row($list);
        $this->assertSame('299.9900', $row->calculated_price);
        $review->approveCurrentPrice($row);
        $review->setManualPrice($this->row($this->hufList), '19990');
        app(ForeignRetailCalculationService::class)->recalculate($this->project, $this->hufList, $list);
        $row->refresh();
        $this->assertSame('269.9900', $row->calculated_price);
        $this->assertSame('299.9900', $row->retained_price);
        $this->assertSame('299.9900', $row->final_price);
        $this->assertNull($row->manual_price);
        $result = $this->import("B10024W27\t269,99", $list);
        $this->assertSame(1, $result['restored_rows']);
        $row->refresh();
        $this->assertSame('269.9900', $row->final_price);
        $this->assertNull($row->manual_price);
        $this->assertNull($row->retained_price);
        $this->assertSame('calculated', $row->status);
        $this->assertNull($row->approved_by);
    }

    public function test_stale_calculation_cannot_clear_a_retained_price(): void
    {
        $review = app(RetailPriceReviewService::class);
        $review->setManualPrice($this->row(), '29.95');
        $review->approveCurrentPrice($this->row());
        $row = $this->row();
        $row->update(['manual_price' => null, 'retained_price' => 29.95]);
        $before = $row->fresh()->getAttributes();
        ExchangeRate::where('currency_id', $this->list->currency_id)->update(['rate_to_huf' => 300]);
        $result = $this->import("B10024W27\t".$row->calculated_price);
        $this->assertSame(1, $result['errors']);
        $this->assertSame(0, $result['updated_rows']);
        $this->assertSame(0, $result['restored_rows']);
        $this->assertSame($before, $row->fresh()->getAttributes());
    }

    public function test_model_rollback_also_restores_cleared_override_and_dependent_review_flags(): void
    {
        $row = $this->row();
        $row->update(['retained_price' => 29.95]);
        $before = $row->fresh()->getAttributes();
        $color = Color::create(['product_id' => $this->product->id, 'code' => 'BK', 'name_hu' => 'BLACK', 'active' => true]);
        $colorRow = $row->replicate();
        $colorRow->color_id = $color->id;
        $colorRow->save(); // Its HUF source is model-level, so this color must be rejected.
        $dependent = PricingCalculationRow::create(['pricing_project_id' => $this->project->id, 'product_id' => $this->product->id,
            'price_list_id' => $this->list->id, 'price_type' => 'outlet', 'currency_id' => $this->list->currency_id,
            'source_retail_row_id' => $row->id, 'calculated_price' => 15, 'requires_review' => false]);
        $result = $this->import("B10024W27\t".$row->calculated_price);
        $this->assertSame(1, $result['errors']);
        $this->assertSame(0, $result['updated_rows']);
        $this->assertSame(0, $result['restored_rows']);
        $this->assertSame(0, $result['entries'][0]['restored_rows']);
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertFalse($dependent->fresh()->requires_review);
    }

    public function test_restored_row_updates_the_report_and_average_without_resetting_table_state(): void
    {
        $this->row()->update(['retained_price' => 29.95]);
        $page = Livewire::test(PricingForeignRetailCalculations::class)->searchTable('B10024W27')->sortTable('final_price', 'desc');
        $page->callAction('importForeignRetailClipboard', ['price_list_id' => $this->list->id,
            'clipboard_data' => "B10024W27\t".$this->row()->calculated_price])->assertHasNoErrors()
            ->assertActionMounted('foreignRetailClipboardResult')->assertSet('tableSearch', 'B10024W27')->assertSet('tableSort', 'final_price:desc');
        $result = $page->get('foreignRetailClipboardResult');
        $this->assertSame(1, $result['restored_rows']);
        $this->assertSame(1, $result['updated_rows']);
        $this->assertArrayNotHasKey('entries', $result);
        $this->assertStringContainsString('Kalkulált árra visszaállítva: 1 ársor', $page->effects['partials']['action-modals'] ?? '');
        $this->assertEqualsWithDelta((float) $this->row()->calculated_price * 400 / 460, $page->instance()->averageCostBasedMultiplier, 0.000001);
        $this->assertNull($this->row()->manual_price);
    }

    public function test_wrong_currency_header_rejects_batch_and_wrong_suffix_or_duplicate_code_is_reported(): void
    {
        foreach (['Kisker ár HUF', 'Manuális ár HUF', 'Manual price CZK', 'Ár PLN'] as $header) {
            try {
                $this->import("Modellkód\t$header\nB10024W27\t2995");
                $this->fail('A wrong-currency header must not be accepted.');
            } catch (DomainException $exception) {
                $this->assertStringContainsString('pénznem', $exception->getMessage());
            }
        }
        $result = $this->import("B10024W27\t29.95 CZK");
        $this->assertSame(1, $result['errors']);
        $result = $this->import("B10024W27\t29.95\nB-10024 W27\t39.95");
        $this->assertSame(2, $result['errors']);
        $this->assertNull($this->row()->manual_price);
    }

    public function test_wrong_currency_list_inactive_list_and_non_retail_lists_are_rejected(): void
    {
        foreach ([['retail', true, 'CZK'], ['outlet', true, 'EUR'], ['wholesale', true, 'EUR'], ['retail', false, 'EUR']] as [$type, $active, $currency]) {
            $this->list->update(['type' => $type, 'active' => $active]);
            try {
                $this->import("B10024W27\t29.95", currency: $currency);
                $this->fail('An invalid list must not be accepted.');
            } catch (DomainException) {
                $this->assertNull($this->row()->manual_price);
            }
        }
    }

    public function test_stale_color_row_rolls_back_changes_to_other_rows_of_the_model(): void
    {
        $color = Color::create(['product_id' => $this->product->id, 'code' => 'BK', 'name_hu' => 'BLACK', 'active' => true]);
        $colorRow = $this->row()->replicate();
        $colorRow->color_id = $color->id;
        $colorRow->save(); // Its model-level HUF source is invalid for this color.
        $result = $this->import("B10024W27\t29.95");
        $this->assertSame(1, $result['errors']);
        $this->assertSame(0, $result['updated_rows']);
        $this->assertNull($this->row()->manual_price);
        $this->assertNull($colorRow->fresh()->manual_price);
    }

    public function test_foreign_action_preserves_filters_sort_and_shows_small_currency_specific_report(): void
    {
        $page = Livewire::test(PricingForeignRetailCalculations::class)->assertActionVisible('importForeignRetailClipboard')
            ->assertActionHidden('importHufRetailClipboard')->searchTable('B10024W27')->sortTable('final_price', 'desc');
        $page->callAction('importForeignRetailClipboard', ['price_list_id' => $this->list->id,
            'clipboard_data' => "B10024W27\t29,95\nMISSING\t15"])->assertHasNoErrors()
            ->assertActionMounted('foreignRetailClipboardResult')->assertSet('tableSearch', 'B10024W27')->assertSet('tableSort', 'final_price:desc');
        $result = $page->get('foreignRetailClipboardResult');
        $this->assertSame('EUR', $result['currency']);
        $this->assertSame(1, $result['not_found']);
        $this->assertArrayNotHasKey('entries', $result);
        $this->assertArrayNotHasKey('row_ids', $result);
        $modal = $page->effects['partials']['action-modals'] ?? '';
        $this->assertStringContainsString('Kalkulált ár (EUR)', $modal);
        $this->assertStringContainsString('Nem található modell', $modal);
        $this->assertEqualsWithDelta(29.95 * 400 / 460, $page->instance()->averageCostBasedMultiplier, 0.000001);
        $page->call('unmountAction')->assertActionNotMounted('foreignRetailClipboardResult');
    }

    public function test_options_include_only_calculated_current_currency_lists_and_currency_switch_refreshes_them(): void
    {
        $eur2 = $this->makeList('EUR', 'Retail_SK');
        $czk = $this->makeList('CZK');
        $page = Livewire::test(PricingForeignRetailCalculations::class)->mountAction('importForeignRetailClipboard');
        $select = collect($page->instance()->getSchema('mountedActionSchema0')->getFlatFields())->firstWhere(fn ($field) => $field->getName() === 'price_list_id');
        $this->assertSame([$this->list->id => $this->list->code, $eur2->id => $eur2->code], $select->getOptions());
        $this->assertNull($select->getState());
        $page->call('unmountAction')->call('selectRetailCurrency', 'CZK')->mountAction('importForeignRetailClipboard');
        $select = collect($page->instance()->getSchema('mountedActionSchema0')->getFlatFields())->firstWhere(fn ($field) => $field->getName() === 'price_list_id');
        $this->assertSame([$czk->id => $czk->code], $select->getOptions());
        $this->assertEquals($czk->id, $select->getState());
        $page->fillForm(['price_list_id' => $this->list->id, 'clipboard_data' => "B10024W27\t29.95"])->callMountedAction();
        $this->assertNull($this->row()->manual_price);
        $this->assertNull($this->row($czk)->manual_price);
    }

    public function test_closed_project_and_read_only_user_cannot_import(): void
    {
        $this->project->update(['status' => 'closed']);
        Livewire::test(PricingForeignRetailCalculations::class)->assertActionHidden('importForeignRetailClipboard');
        try {
            $this->import("B10024W27\t29.95");
            $this->fail('A closed project must not be changed.');
        } catch (DomainException) {
            $this->assertNull($this->row()->manual_price);
        }
        $this->project->update(['status' => 'active']);
        $reader = User::factory()->create();
        $reader->givePermissionTo(array_map(fn ($name) => Permission::findOrCreate($name, 'web'), [
            'View:PricingForeignRetailCalculations', 'ViewAny:PricingCalculationRow',
        ]));
        $this->actingAs($reader);
        Livewire::test(PricingForeignRetailCalculations::class)->assertActionHidden('importForeignRetailClipboard')
            ->mountAction('importForeignRetailClipboard')->assertActionNotMounted('importForeignRetailClipboard');
        $this->expectException(AuthorizationException::class);
        $this->import("B10024W27\t29.95");
    }

    public function test_editor_needs_only_foreign_page_and_row_permissions_and_revocation_is_rechecked(): void
    {
        $editor = User::factory()->create();
        $editor->givePermissionTo(array_map(fn ($name) => Permission::findOrCreate($name, 'web'), [
            'View:PricingForeignRetailCalculations', 'ViewAny:PricingCalculationRow', 'Update:PricingCalculationRow',
        ]));
        $this->actingAs($editor);
        $page = Livewire::test(PricingForeignRetailCalculations::class)->callAction('importForeignRetailClipboard', [
            'price_list_id' => $this->list->id, 'clipboard_data' => "B10024W27\t29.95",
        ])->assertHasNoErrors()->assertActionMounted('foreignRetailClipboardResult')->call('unmountAction')
            ->mountAction('importForeignRetailClipboard');
        $this->assertSame('29.9500', $this->row()->manual_price);
        $editor->revokePermissionTo('Update:PricingCalculationRow');
        $page->fillForm(['price_list_id' => $this->list->id, 'clipboard_data' => "B10024W27\t39.95"])->callMountedAction();
        $this->assertSame('29.9500', $this->row()->manual_price);
    }
}

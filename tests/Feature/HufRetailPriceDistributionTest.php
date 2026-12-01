<?php

namespace Tests\Feature;

use App\Exports\AdminTableExport;
use App\Filament\Pages\PricingCostCalculations;
use App\Filament\Pages\PricingDistributorCalculations;
use App\Filament\Pages\PricingForeignRetailCalculations;
use App\Filament\Pages\PricingForeignRetailPriceDistribution;
use App\Filament\Pages\PricingHufRetailCalculations;
use App\Filament\Pages\PricingHufRetailPriceDistribution;
use App\Filament\Pages\PricingProductOverview;
use App\Filament\Pages\PricingWholesaleCalculations;
use App\Filament\Resources\PricingCalculationRows\Pages\ListPricingCalculationRows;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ItemMainGroup;
use App\Models\PriceList;
use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use App\Models\Product;
use App\Models\Season;
use App\Models\User;
use App\Services\Pricing\HufRetailPriceDistribution;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HufRetailPriceDistributionTest extends TestCase
{
    use RefreshDatabase;

    private PricingProject $project;

    private PricingProject $other;

    private PriceList $list;

    private PriceList $otherList;

    private array $products = [];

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
        $this->project = PricingProject::create(['season_id' => $season->id, 'name' => '2027 AW táska', 'status' => 'active', 'active' => true]);
        $this->other = PricingProject::create(['season_id' => $season->id, 'name' => 'Másik projekt', 'status' => 'active', 'active' => true]);
        $groups = [];
        foreach (['B02' => 'Tornazsák', 'B03' => 'Oldaltáska'] as $code => $name) {
            $groups[] = ItemMainGroup::create(['code' => $code, 'name' => $name, 'active' => true]);
        }
        foreach (range(0, 2) as $index) {
            $product = Product::create(['season_id' => $season->id, 'item_main_group_id' => $groups[$index === 2 ? 1 : 0]->id,
                'model_code' => 'MODEL'.$index, 'name_hu' => 'Modell '.$index, 'active' => true]);
            $this->products[] = $product;
            $this->project->products()->attach($product);
            if ($index < 2) {
                foreach (['BLUE' => true, 'RED' => true, 'OLD' => false] as $code => $active) {
                    Color::create(['product_id' => $product->id, 'code' => $code, 'name_hu' => $code, 'active' => $active]);
                }
            }
        }
        $this->list = PriceList::create(['code' => 'RETAIL_HU', 'name' => 'Kisker', 'type' => 'retail', 'currency_id' => $huf->id, 'active' => true]);
        $this->otherList = PriceList::create(['code' => 'RETAIL_HU_2', 'name' => 'Másik kisker', 'type' => 'retail', 'currency_id' => $huf->id, 'active' => true]);
        foreach ($this->products[0]->colors()->where('active', true)->get() as $color) {
            $this->row(0, 3990, ['manual_price' => 4990, 'color_id' => $color->id]);
        }
        $this->row(1, 4590, ['manual_price' => 4990]);
        $this->row(2, 7990);
        $this->row(0, 5990, ['price_list_id' => $this->otherList->id]);
        $this->row(2, 19990, ['pricing_project_id' => $this->other->id]);
        $this->row(1, 2990, ['price_type' => 'outlet']);
        $foreign = PriceList::create(['code' => 'RETAIL_EUR', 'name' => 'Euró kisker', 'type' => 'retail', 'currency_id' => $eur->id, 'active' => true]);
        $this->row(0, 19.95, ['price_list_id' => $foreign->id, 'currency_id' => $eur->id]);
    }

    private function row(int $product, float $price, array $attributes = []): PricingCalculationRow
    {
        return PricingCalculationRow::create($attributes + ['pricing_project_id' => $this->project->id,
            'product_id' => $this->products[$product]->id, 'price_list_id' => $this->list->id,
            'currency_id' => $this->list->currency_id, 'price_type' => 'retail', 'calculated_price' => $price]);
    }

    public function test_distribution_uses_final_prices_deduplicates_models_and_counts_only_active_colors(): void
    {
        $rows = app(HufRetailPriceDistribution::class)->query($this->project->id)->get();
        $this->assertCount(3, $rows);
        $bucket = $rows->first(fn ($row) => $row->price_list_id === $this->list->id && (float) $row->final_price === 4990.0);
        $this->assertSame(2, $bucket->model_count);
        $this->assertSame(4, $bucket->color_count);
        $this->assertSame('B02', $bucket->itemMainGroup->code);
        $this->assertSame('2027 AW táska', $bucket->pricingProject->name);
        $this->assertSame(0, $rows->firstWhere('final_price', '7990.0000')->color_count);
        $this->assertSame(2, $rows->firstWhere('price_list_id', $this->otherList->id)->color_count);
        $this->assertFalse($rows->contains(fn ($row) => (float) $row->final_price === 3990.0));
    }

    public function test_page_requires_project_and_supports_filters_sorting_count_search_and_filtered_excel(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $page = Livewire::test(PricingHufRetailPriceDistribution::class)->assertCountTableRecords(0)
            ->call('selectPricingProject', $this->project->id)->assertCountTableRecords(3)
            ->sortTable('model_count', 'desc');
        $this->assertSame(2, $page->instance()->getTableRecords()->first()->model_count);
        $page->searchTableColumns(['model_count' => '2'])->assertCountTableRecords(1)
            ->searchTableColumns([])->filterTable('price_list_id', [$this->otherList->id])->assertCountTableRecords(1)
            ->filterTable('item_main_group_id', [$this->products[0]->item_main_group_id])->assertCountTableRecords(1);
        Excel::fake();
        $page->callTableAction('exportExcel');
        Excel::assertDownloaded('pricing_calculation_rows-'.now()->format('Ymd-His').'.xlsx', function (AdminTableExport $export): bool {
            $this->assertSame(['Árprojekt', 'Árlista', 'Főcsoport kód', 'Főcsoport név', 'Végleges kisker HUF',
                'Modellek száma', 'Színállások száma'], $export->headings());
            $this->assertSame(1, $export->query()->count());
            $this->assertSame(['2027 AW táska', 'RETAIL_HU_2', 'B02', 'B02-Tornazsák', 5990.0, 1, 2], $export->map($export->query()->first()));

            return true;
        });
    }

    public function test_closed_project_is_available_only_in_archive_and_unauthorized_user_cannot_open_page(): void
    {
        $this->project->update(['status' => 'closed']);
        Livewire::test(PricingHufRetailPriceDistribution::class)->call('setPricingArchive', true)
            ->assertSet('pricingProjectId', $this->project->id)->assertCountTableRecords(3);
        $this->actingAs(User::factory()->create());
        $this->assertFalse(PricingHufRetailPriceDistribution::canAccess());
        Livewire::test(PricingHufRetailPriceDistribution::class)->assertForbidden();
    }

    public function test_existing_huf_retail_read_permissions_are_sufficient_without_new_write_permissions(): void
    {
        $user = User::factory()->create();
        foreach (['ViewAny:PricingCalculationRow', 'View:PricingHufRetailCalculations'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        $this->assertTrue(PricingHufRetailPriceDistribution::canAccess());
        Livewire::test(PricingHufRetailPriceDistribution::class)->call('selectPricingProject', $this->project->id)
            ->assertCountTableRecords(3);
    }

    private function foreignList(string $code): PriceList
    {
        $currency = Currency::firstOrCreate(['code' => $code], ['name' => $code, 'active' => true]);

        return PriceList::firstOrCreate(['code' => 'RETAIL_'.$code], ['name_hu' => $code.' kisker',
            'type' => 'retail', 'currency_id' => $currency->id, 'active' => true]);
    }

    public function test_foreign_distribution_is_currency_project_and_list_scoped_and_uses_final_prices(): void
    {
        $eur = $this->foreignList('EUR');
        foreach ($this->products[0]->colors()->where('active', true)->get() as $color) {
            $this->row(0, 29.95, ['price_list_id' => $eur->id, 'currency_id' => $eur->currency_id,
                'manual_price' => 19.95, 'color_id' => $color->id]);
        }
        $this->row(1, 24.95, ['price_list_id' => $eur->id, 'currency_id' => $eur->currency_id, 'retained_price' => 19.95]);
        $this->row(2, 15, ['price_list_id' => $eur->id, 'currency_id' => $eur->currency_id, 'price_type' => 'outlet']);
        $this->row(2, 9.95, ['price_list_id' => $eur->id, 'currency_id' => $eur->currency_id, 'pricing_project_id' => $this->other->id]);
        foreach (['CZK' => 499, 'RON' => 89.95, 'PLN' => 79.95] as $code => $price) {
            $list = $this->foreignList($code);
            $this->row(2, $price, ['price_list_id' => $list->id, 'currency_id' => $list->currency_id]);
            $row = app(HufRetailPriceDistribution::class)->query($this->project->id, $code)->sole();
            $this->assertEquals($price, $row->final_price);
            $this->assertSame(1, $row->model_count);
            $this->assertSame(0, $row->color_count);
        }
        $row = app(HufRetailPriceDistribution::class)->query($this->project->id, 'EUR')->sole();
        $this->assertEquals(19.95, $row->final_price);
        $this->assertSame(2, $row->model_count);
        $this->assertSame(4, $row->color_count);
        $this->assertCount(3, app(HufRetailPriceDistribution::class)->query($this->project->id)->get());
    }

    public function test_foreign_page_opens_selected_currency_and_exports_filtered_rows_with_currency_heading(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $list = $this->foreignList('CZK');
        $this->row(2, 499, ['price_list_id' => $list->id, 'currency_id' => $list->currency_id]);
        $page = Livewire::withQueryParams(['currency' => 'CZK'])->test(PricingForeignRetailPriceDistribution::class)
            ->assertSet('retailCurrency', 'CZK')->call('selectPricingProject', $this->project->id)->assertCountTableRecords(1)
            ->filterTable('price_list_id', [$list->id])->filterTable('item_main_group_id', [$this->products[2]->item_main_group_id]);
        $filter = $page->instance()->getTable()->getFilter('item_main_group_id');
        $this->assertTrue($filter->isMultiple());
        $field = $page->instance()->getTableFiltersForm()->getComponentByStatePath('item_main_group_id')->getChildSchema()->getFlatFields()['values'];
        $this->assertSame('B03-Oldaltáska', $field->getOptions()[$this->products[2]->item_main_group_id]);
        $this->assertSame([$this->products[2]->item_main_group_id => 'B03-Oldaltáska'], $field->getSearchResults('B03'));
        Excel::fake();
        $page->callTableAction('exportExcel');
        Excel::assertDownloaded('pricing_calculation_rows-'.now()->format('Ymd-His').'.xlsx', function (AdminTableExport $export): bool {
            $this->assertContains('Végleges kisker CZK', $export->headings());
            $this->assertSame(['2027 AW táska', 'RETAIL_CZK', 'B03', 'B03-Oldaltáska', 499.0, 1, 0], $export->map($export->query()->sole()));

            return true;
        });
        $page->call('selectRetailCurrency', 'EUR')->assertSet('retailCurrency', 'EUR')->assertCountTableRecords(1);
        $this->assertSame([], $page->instance()->tableFilters['price_list_id']['values'] ?? []);
        Livewire::withQueryParams([])->test(PricingForeignRetailPriceDistribution::class)->assertSet('retailCurrency', 'EUR');
        $page->call('selectRetailCurrency', 'USD')->assertStatus(422);
        Livewire::withQueryParams(['currency' => 'HUF'])->test(PricingForeignRetailPriceDistribution::class)->assertStatus(422);
    }

    public function test_distribution_button_carries_currency_and_foreign_read_permissions_are_sufficient(): void
    {
        $page = Livewire::test(PricingForeignRetailCalculations::class)->call('selectRetailCurrency', 'PLN');
        $action = $page->instance()->getAction('priceDistribution');
        $this->assertNotNull($action);
        $this->assertStringContainsString('currency=PLN', $action->getUrl());
        $user = User::factory()->create();
        foreach (['ViewAny:PricingCalculationRow', 'View:PricingForeignRetailCalculations'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        $this->assertTrue(PricingForeignRetailPriceDistribution::canAccess());
        $this->assertFalse(PricingHufRetailPriceDistribution::canAccess());
        Livewire::withQueryParams([])->test(PricingForeignRetailPriceDistribution::class)
            ->call('selectPricingProject', $this->project->id)->call('selectRetailCurrency', 'EUR')->assertCountTableRecords(1);
        $this->project->update(['status' => 'closed']);
        Livewire::withQueryParams([])->test(PricingForeignRetailPriceDistribution::class)->assertCountTableRecords(0)
            ->call('setPricingArchive', true)->assertCountTableRecords(1);
        $this->actingAs(User::factory()->create());
        Livewire::test(PricingForeignRetailPriceDistribution::class)->assertForbidden();
    }

    public function test_foreign_distribution_remembers_filters_when_reopening_the_same_currency(): void
    {
        $list = $this->foreignList('CZK');
        $this->row(2, 499, ['price_list_id' => $list->id, 'currency_id' => $list->currency_id]);
        Livewire::test(PricingForeignRetailPriceDistribution::class)->call('selectPricingProject', $this->project->id)
            ->call('selectRetailCurrency', 'CZK')->filterTable('price_list_id', [$list->id])
            ->filterTable('item_main_group_id', [$this->products[2]->item_main_group_id]);
        $page = Livewire::test(PricingForeignRetailPriceDistribution::class)->assertSet('retailCurrency', 'CZK')->assertCountTableRecords(1);
        $this->assertEquals([$list->id], $page->instance()->tableFilters['price_list_id']['values']);
        $this->assertEquals([$this->products[2]->item_main_group_id], $page->instance()->tableFilters['item_main_group_id']['values']);
    }

    public function test_pricing_lists_show_group_codes_and_combined_names_and_offer_multi_group_filters(): void
    {
        $record = PricingCalculationRow::with('product.itemMainGroup')->where('product_id', $this->products[0]->id)->firstOrFail();
        foreach ([PricingCostCalculations::class, PricingHufRetailCalculations::class, PricingForeignRetailCalculations::class,
            PricingWholesaleCalculations::class, PricingDistributorCalculations::class, PricingProductOverview::class,
            ListPricingCalculationRows::class] as $class) {
            $page = Livewire::test($class)->assertTableColumnExists('product.itemMainGroup.code')->assertTableColumnExists('product.itemMainGroup.name');
            $table = $page->instance()->getTable();
            $column = $table->getColumn('product.itemMainGroup.name')->record($record);
            $this->assertSame('B02-Tornazsák', $column->getState(), $class);
            $filter = $table->getFilter('common_item_main_group_id');
            $this->assertTrue($filter->isMultiple(), $class);
            $this->assertSame('B02-Tornazsák', $filter->getOptions()[$this->products[0]->item_main_group_id], $class);
        }
        $page = Livewire::test(PricingHufRetailCalculations::class)->call('selectPricingProject', $this->project->id)
            ->filterTable('common_item_main_group_id', [$this->products[0]->item_main_group_id, $this->products[2]->item_main_group_id]);
        $this->assertCount(3, $page->instance()->getFilteredTableQuery()->get()->pluck('product_id')->unique());
        $page->filterTable('common_item_main_group_id', [$this->products[2]->item_main_group_id]);
        $this->assertSame([$this->products[2]->id], $page->instance()->getFilteredTableQuery()->pluck('product_id')->unique()->values()->all());
        $page->removeTableFilter('common_item_main_group_id')->searchTableColumns(['product.itemMainGroup.name' => 'B02']);
        $this->assertSame([$this->products[0]->id, $this->products[1]->id], $page->instance()->getFilteredTableQuery()->get()->pluck('product_id')->unique()->sort()->values()->all());
    }
}

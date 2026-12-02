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
use App\Filament\Resources\PricingCalculationRows\Pages\ListPricingCalculationRows;
use App\Models\Currency;
use App\Models\ItemMainGroup;
use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use App\Models\Product;
use App\Models\Season;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PricingCatalogOrderColumnsTest extends TestCase
{
    use RefreshDatabase;

    private PricingCalculationRow $first;

    private PricingCalculationRow $second;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'active' => true]);
        $project = PricingProject::create(['season_id' => $season->id, 'name' => 'Árak', 'status' => 'active']);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $group = ItemMainGroup::create(['code' => 'B10', 'name' => 'Táska', 'active' => true]);
        foreach (['first' => [100, 20], 'second' => [20, 100]] as $key => [$groupSort, $sort]) {
            $product = Product::create(['season_id' => $season->id, 'item_main_group_id' => $group->id, 'model_code' => strtoupper($key),
                'name_hu' => $key, 'catalog_group_name_hu' => 'Táskák', 'catalog_group_sort' => $groupSort,
                'catalog_sort' => $sort, 'active' => true]);
            $project->products()->attach($product);
            $this->{$key} = PricingCalculationRow::create(['pricing_project_id' => $project->id,
                'product_id' => $product->id, 'currency_id' => $currency->id, 'price_type' => 'cost', 'calculated_price' => 100]);
        }
    }

    public static function pricingPages(): array
    {
        return array_map(fn ($page) => [$page], [PricingCostCalculations::class, PricingHufRetailCalculations::class,
            PricingForeignRetailCalculations::class, PricingWholesaleCalculations::class, PricingDistributorCalculations::class,
            PricingProductOverview::class, PricingProductWorkspace::class, ListPricingCalculationRows::class]);
    }

    #[DataProvider('pricingPages')]
    public function test_every_product_pricing_list_has_configurable_catalog_order_columns(string $pageClass): void
    {
        $page = Livewire::test($pageClass);
        foreach (['product.catalog_group_sort' => 'Katalóguscsoport sorrend', 'product.catalog_sort' => 'Katalógus sorrend'] as $name => $label) {
            $page->assertTableColumnExists($name);
            $column = $page->instance()->getTable()->getColumn($name);
            $this->assertSame($label, $column->getLabel());
            $this->assertTrue($column->isSortable());
            $this->assertTrue($column->isIndividuallySearchable());
            $this->assertTrue($column->isToggleable());
            $this->assertTrue($column->isNumeric());
            $this->assertArrayHasKey($name, $page->instance()->getTable()->getVisibleColumns());
        }
    }

    public function test_both_columns_sort_numerically_and_filter_by_the_product_fields(): void
    {
        $page = Livewire::test(ListPricingCalculationRows::class);
        $page->sortTable('product.catalog_group_sort', 'asc')->assertCanSeeTableRecords([$this->second, $this->first], inOrder: true);
        $page->sortTable('product.catalog_group_sort', 'desc')->assertCanSeeTableRecords([$this->first, $this->second], inOrder: true);
        $page->sortTable('product.catalog_sort', 'asc')->assertCanSeeTableRecords([$this->first, $this->second], inOrder: true);
        $page->sortTable('product.catalog_sort', 'desc')->assertCanSeeTableRecords([$this->second, $this->first], inOrder: true);
        $page->searchTableColumns(['product.catalog_group_sort' => '100'])->assertCanSeeTableRecords([$this->first])->assertCanNotSeeTableRecords([$this->second]);
        $page->searchTableColumns(['product.catalog_group_sort' => '', 'product.catalog_sort' => '100'])->assertCanSeeTableRecords([$this->second])->assertCanNotSeeTableRecords([$this->first]);
    }

    public function test_export_uses_product_order_values_as_numbers(): void
    {
        $table = Livewire::test(ListPricingCalculationRows::class)->instance()->getTable();
        $export = new AdminTableExport(PricingCalculationRow::query(), [
            $table->getColumn('product.catalog_group_sort'), $table->getColumn('product.catalog_sort'),
        ]);
        $this->assertSame(['Katalóguscsoport sorrend', 'Katalógus sorrend'], $export->headings());
        $this->assertEquals([100, 20], $export->map($this->first));
        $this->first->product->update(['catalog_group_sort' => 0, 'catalog_sort' => null]);
        $this->first->unsetRelation('product');
        $this->assertSame([0, null], $export->map($this->first));
    }
}

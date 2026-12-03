<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\PricingCostCalculations;
use App\Filament\Resources\Brands\Pages\ListBrands;
use App\Filament\Resources\Currencies\Pages\ListCurrencies;
use App\Filament\Resources\PricingProjects\Pages\EditPricingProject;
use App\Filament\Resources\PricingProjects\RelationManagers\ProductsRelationManager;
use App\Filament\Support\AdminTable;
use App\Models\AdminColumnPreset;
use App\Models\AdminUiPreference;
use App\Models\Currency;
use App\Models\ItemMainGroup;
use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use App\Models\Product;
use App\Models\Season;
use App\Models\User;
use App\Services\Admin\ColumnPresetService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ColumnPresetTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->owner = $this->admin();
        $this->actingAs($this->owner);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        return $user;
    }

    public function test_toolbar_actions_save_and_load_a_named_layout_without_changing_list_state(): void
    {
        $page = Livewire::test(ListBrands::class)->assertSee('Oszlopnézetek');
        $this->assertInstanceOf(AdminTable::class, $page->instance()->getTable());
        $columns = $page->instance()->tableColumns;
        foreach ($columns as &$column) {
            if ($column['name'] === 'active') {
                $column['isToggled'] = false;
            }
        }
        unset($column);
        $page->call('applyTableColumnManager', $columns)
            ->callTableAction('saveColumnPreset', data: ['name' => 'Kompakt', 'notes' => 'Csak az azonosítók.'])
            ->assertHasNoErrors();
        $preset = AdminColumnPreset::sole();
        $this->assertSame($this->owner->id, $preset->user_id);
        $this->assertSame('Csak az azonosítók.', $preset->notes);
        $this->assertFalse(collect($preset->settings['columns'])->firstWhere('name', 'active')['isToggled']);
        $this->assertArrayNotHasKey('filters', $preset->settings);
        $page->call('resetTableColumnManager')->searchTable('nem változhat')
            ->callTableAction('loadColumnPreset', data: ['preset_id' => $preset->id])->assertHasNoErrors();
        $this->assertSame('nem változhat', $page->instance()->tableSearch);
        $this->assertFalse(collect($page->instance()->tableColumns)->firstWhere('name', 'active')['isToggled']);
        $this->assertSame($preset->settings, $preset->fresh()->settings);
    }

    public function test_another_admin_can_load_and_save_as_but_cannot_update_or_delete_the_original(): void
    {
        $service = new ColumnPresetService;
        $page = Livewire::test(ListBrands::class);
        $preset = $service->save($page->instance()->getTable(), ['name' => 'Megosztott', 'notes' => 'Eredeti']);
        $other = $this->admin();
        $this->actingAs($other);
        $page = Livewire::test(ListBrands::class);
        $table = $page->instance()->getTable();
        $service->apply($table, $preset->id);
        $this->assertSame(1, $service->presets($table)->count());
        $this->assertSame(0, $service->presets($table, true)->count());
        $copy = $service->save($table, ['name' => 'Saját másolat', 'notes' => 'Másolat']);
        $this->assertSame($other->id, $copy->user_id);
        $this->assertSame($preset->settings, $copy->settings);
        foreach (['save', 'delete'] as $method) {
            try {
                $method === 'save' ? $service->save($table, ['name' => 'Tiltott'], $preset->id) : $service->delete($table, $preset->id);
                $this->fail('Another owner must not be modified, even by a super admin.');
            } catch (ModelNotFoundException) {
                $this->assertSame('Megosztott', $preset->fresh()->name);
                $this->assertSame('Eredeti', $preset->fresh()->notes);
            }
        }
        $service->save($table, ['name' => 'Átnevezett', 'notes' => 'Új megjegyzés'], $copy->id);
        $this->assertSame('Átnevezett', $copy->fresh()->name);
        $service->delete($table, $copy->id);
        $this->assertModelMissing($copy);
        $this->assertModelExists($preset);
    }

    public function test_layouts_are_scoped_to_the_table_and_duplicate_own_names_are_rejected(): void
    {
        $service = new ColumnPresetService;
        $table = Livewire::test(ListBrands::class)->instance()->getTable();
        $preset = $service->save($table, ['name' => ' Kompakt ']);
        $this->assertSame('Kompakt', $preset->name);
        $currencies = Livewire::test(ListCurrencies::class)->instance()->getTable();
        $this->assertSame(0, $service->presets($currencies)->count());
        try {
            $service->apply($currencies, $preset->id);
            $this->fail('A layout from a different table cannot be applied.');
        } catch (ModelNotFoundException) {
            $this->assertSame(1, AdminColumnPreset::count());
        }
        $this->expectException(ValidationException::class);
        $service->save($table, ['name' => 'kompakt']);
    }

    public function test_pricing_layout_round_trip_includes_widths_decimals_and_order_but_not_business_data(): void
    {
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'active' => true]);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $group = ItemMainGroup::create(['code' => 'A', 'name' => 'Teszt', 'active' => true]);
        $product = Product::create(['season_id' => $season->id, 'item_main_group_id' => $group->id,
            'model_code' => 'A', 'name_hu' => 'Termék', 'active' => true]);
        $project = PricingProject::create(['season_id' => $season->id, 'name' => 'Teszt', 'status' => 'active', 'active' => true]);
        $row = PricingCalculationRow::create(['pricing_project_id' => $project->id, 'product_id' => $product->id,
            'currency_id' => $currency->id, 'price_type' => 'cost', 'calculated_price' => 123.4567]);
        $before = $row->fresh()->getAttributes();
        $page = Livewire::test(PricingCostCalculations::class);
        $page->call('savePricingColumnWidths', ['calculated-price' => 187])
            ->call('savePricingDecimalPlaces', ['calculated_price' => 2]);
        $columns = array_reverse($page->instance()->tableColumns);
        $page->call('applyTableColumnManager', $columns, true)
            ->callTableAction('saveColumnPreset', data: ['name' => 'Pénzügyi', 'notes' => 'Két tizedes']);
        $preset = AdminColumnPreset::sole();
        $this->assertSame(['calculated-price' => 187], $preset->settings['widths']);
        $this->assertSame(['calculated_price' => 2], $preset->settings['decimals']);
        $page->call('resetTableColumnManager')->call('resetPricingColumnWidths')
            ->call('savePricingDecimalPlaces', ['calculated_price' => 0])
            ->callTableAction('loadColumnPreset', data: ['preset_id' => $preset->id])->assertHasNoErrors()
            ->assertDispatched('admin-column-preset-loaded');
        $this->assertSame(['calculated-price' => 187], $page->instance()->pricingColumnWidths);
        $this->assertSame(['calculated_price' => 2], $page->instance()->pricingDecimalPlaces);
        $this->assertSame(array_column($columns, 'name'), array_column($page->instance()->tableColumns, 'name'));
        $this->assertSame($before, $row->fresh()->getAttributes());
        $reopened = Livewire::test(PricingCostCalculations::class);
        $this->assertSame(['calculated-price' => 187], $reopened->instance()->pricingColumnWidths);
        $this->assertSame(['calculated_price' => 2], $reopened->instance()->pricingDecimalPlaces);
        $this->assertSame(array_column($columns, 'name'), array_column($reopened->instance()->tableColumns, 'name'));
        $this->assertGreaterThan(0, AdminUiPreference::where('user_id', $this->owner->id)->count());
        if (getenv('COLUMN_PRESETS_CAPTURE') === '1') {
            File::ensureDirectoryExists(base_path('.tmp/column-presets-qa'));
            File::put(base_path('.tmp/column-presets-qa/page.html'),
                $this->get(PricingCostCalculations::getUrl())->assertOk()->getContent());
        }
    }

    public function test_stale_presets_ignore_removed_columns_and_cannot_override_current_column_metadata(): void
    {
        $service = new ColumnPresetService;
        $page = Livewire::test(ListBrands::class);
        $table = $page->instance()->getTable();
        $defaults = $page->instance()->getDefaultTableColumnState();
        $preset = $service->save($table, ['name' => 'Régi nézet']);
        $preset->update(['settings' => ['version' => 1, 'columns' => [
            ['type' => 'column', 'name' => '__removed', 'isToggled' => true],
            ['type' => 'column', 'name' => 'code', 'isToggled' => false, 'isHidden' => false,
                'isToggleable' => true, 'label' => '<script>nem futhat</script>'],
        ]]]);
        $service->apply($table, $preset->id);
        $actual = $page->instance()->tableColumns;
        $this->assertSame(array_column($defaults, 'name'), array_column($actual, 'name'));
        $this->assertNotContains('__removed', array_column($actual, 'name'));
        foreach ($defaults as $index => $column) {
            $expected = $column;
            if ($column['name'] === 'code' && $column['isToggleable']) {
                $expected['isToggled'] = false;
            }
            $this->assertSame($expected, $actual[$index]);
        }
    }

    public function test_invalid_name_or_notes_do_not_create_presets(): void
    {
        $page = Livewire::test(ListBrands::class);
        foreach ([['name' => ' '], ['name' => str_repeat('a', 101)], ['name' => 'Név', 'notes' => str_repeat('a', 1001)]] as $data) {
            try {
                app(ColumnPresetService::class)->save($page->instance()->getTable(), $data);
                $this->fail('Invalid metadata must not be stored.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('admin_column_presets', 0);
            }
        }
    }

    public function test_direct_calls_require_admin_panel_access_and_current_table_permission(): void
    {
        $table = Livewire::test(ListBrands::class)->instance()->getTable();
        $stranger = User::factory()->create();
        $this->actingAs($stranger);
        $this->assertFalse(app(ColumnPresetService::class)->canUse($table));
        try {
            app(ColumnPresetService::class)->save($table, ['name' => 'Tiltott']);
            $this->fail('No panel access must deny direct calls.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $stranger->assignRole(Role::findOrCreate('viewer', 'web'));
        $this->assertFalse(app(ColumnPresetService::class)->canUse($table), 'A role alone does not grant access to this resource.');
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(null);
        $this->assertFalse(app(ColumnPresetService::class)->canUse($table));
        $this->assertDatabaseCount('admin_column_presets', 0);
    }

    public function test_own_update_and_delete_actions_work_from_the_toolbar(): void
    {
        $page = Livewire::test(ListBrands::class)
            ->callTableAction('saveColumnPreset', data: ['name' => 'Első', 'notes' => 'Régi'])->assertHasNoErrors();
        $id = AdminColumnPreset::sole()->id;
        $page->callTableAction('updateColumnPreset', data: ['preset_id' => $id, 'name' => 'Második', 'notes' => 'Új'])
            ->assertHasNoErrors();
        $this->assertSame('Második', AdminColumnPreset::sole()->name);
        $this->assertSame('Új', AdminColumnPreset::sole()->notes);
        $page->callTableAction('deleteColumnPreset', data: ['preset_id' => $id])->assertHasNoErrors();
        $this->assertDatabaseCount('admin_column_presets', 0);
    }

    public function test_duplicate_name_errors_are_displayed_at_the_name_field_in_the_save_modal(): void
    {
        Livewire::test(ListBrands::class)
            ->callTableAction('saveColumnPreset', data: ['name' => 'Nézet'])->assertHasNoErrors()
            ->callTableAction('saveColumnPreset', data: ['name' => 'NÉZET'])
            ->assertHasTableActionErrors(['name']);
        $this->assertDatabaseCount('admin_column_presets', 1);
    }

    public function test_relation_lists_share_layouts_across_owner_records_without_copying_project_data(): void
    {
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'active' => true]);
        $projects = collect(['Első', 'Második'])->map(fn ($name) => PricingProject::create([
            'season_id' => $season->id, 'name' => $name, 'status' => 'active', 'active' => true,
        ]));
        $first = Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $projects[0], 'pageClass' => EditPricingProject::class])
            ->callTableAction('saveColumnPreset', data: ['name' => 'Terméklista', 'notes' => 'Projektfüggetlen elrendezés'])
            ->assertHasNoErrors();
        $preset = AdminColumnPreset::sole();
        $second = Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $projects[1], 'pageClass' => EditPricingProject::class])
            ->callTableAction('loadColumnPreset', data: ['preset_id' => $preset->id])->assertHasNoErrors();
        $service = new ColumnPresetService;
        $this->assertSame($service->tableKey($first->instance()->getTable()), $service->tableKey($second->instance()->getTable()));
        $this->assertDatabaseCount('pricing_project_products', 0);
        $this->assertDatabaseCount('pricing_calculation_rows', 0);
    }

    public function test_load_selector_shows_author_and_notes_and_edit_selector_only_lists_own_presets(): void
    {
        $service = new ColumnPresetService;
        $preset = $service->save(Livewire::test(ListBrands::class)->instance()->getTable(), ['name' => 'Eredeti', 'notes' => 'Más felhasználó megjegyzése']);
        $other = $this->admin();
        $this->actingAs($other);
        $page = Livewire::test(ListBrands::class);
        $copy = $service->save($page->instance()->getTable(), ['name' => 'Saját', 'notes' => 'Saját megjegyzés']);
        $page->mountTableAction('loadColumnPreset')
            ->set('mountedActions.0.data.preset_id', $preset->id)
            ->assertSet('mountedActions.0.data.preview_notes', $preset->notes);
        $schema = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName());
        $options = $schema->getComponentByStatePath('preset_id')->getOptions();
        $this->assertSame('Eredeti — '.$this->owner->name, $options['Mások nézetei'][$preset->id]);
        $this->assertSame('Saját', $options['Saját nézetek'][$copy->id]);
        $page->call('unmountAction')->mountTableAction('updateColumnPreset')
            ->set('mountedActions.0.data.preset_id', $copy->id)
            ->assertSet('mountedActions.0.data.name', 'Saját')
            ->assertSet('mountedActions.0.data.notes', 'Saját megjegyzés');
        $schema = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName());
        $options = $schema->getComponentByStatePath('preset_id')->getOptions();
        $this->assertArrayNotHasKey('Mások nézetei', $options);
        $this->assertArrayHasKey($copy->id, $options['Saját nézetek']);
    }
}

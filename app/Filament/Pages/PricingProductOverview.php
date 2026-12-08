<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminResourceTable;
use App\Filament\Support\Concerns\HasPricingProjectContext;
use App\Filament\Support\Concerns\HasPricingTablePreferences;
use App\Filament\Support\Concerns\HasProductPricingEditor;
use App\Filament\Support\PricingGrid;
use App\Filament\Support\PricingHistoricalColumns;
use App\Filament\Support\PricingMultiplierComparison;
use App\Models\AdminUiPreference;
use App\Models\PriceList;
use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use App\Services\Pricing\PreviousSeasonRetailPriceService;
use App\Services\Pricing\PricingOverviewQuery;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class PricingProductOverview extends Page implements HasTable
{
    use HasPageShield { canAccess as protected canAccessUsingPagePermission; }
    use HasPricingProjectContext { setPricingArchive as protected setSinglePricingArchive; }
    use HasPricingTablePreferences, InteractsWithTable {
        HasPricingTablePreferences::loadTableColumnsFromSession insteadof InteractsWithTable;
        HasPricingTablePreferences::persistTableColumns insteadof InteractsWithTable;
        HasPricingTablePreferences::persistHasReorderedTableColumns insteadof InteractsWithTable;
    }
    use HasProductPricingEditor;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static string|\UnitEnum|null $navigationGroup = 'Árképzés';

    protected static ?string $navigationLabel = 'Teljes áráttekintés';

    protected static ?string $title = 'Termékek összes ára és paraméterei';

    protected static ?int $navigationSort = 40;

    protected string $view = 'filament.pages.pricing-cost-calculations';

    #[Locked]
    public array $overviewProjectIds = [];

    public array $overviewProjectSelection = [];

    public static function canAccess(): bool
    {
        return static::canAccessUsingPagePermission() && Gate::allows('viewAny', PricingCalculationRow::class);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->initialisePricingProjectContext();
        $saved = $this->supportsMultiplePricingProjects()
            ? AdminUiPreference::where('user_id', auth()->id())->where('preference_key', 'pricing_product_overview_projects')->first()?->value : null;
        $ids = is_array($saved) && ($saved['archive'] ?? null) === $this->pricingArchive
            ? ($saved['ids'] ?? []) : ($this->pricingProjectId ? [$this->pricingProjectId] : []);
        $this->overviewProjectIds = $this->pricingProjectOptions->whereIn('id', is_array($ids) ? $ids : [])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->overviewProjectSelection = $this->overviewProjectIds;
        $this->pricingProjectId = count($this->overviewProjectIds) === 1 ? $this->overviewProjectIds[0] : null;
        unset($this->pricingSelectedProject);
        $this->pricingColumnWidths = $this->loadPricingColumnWidths();
        $this->pricingDecimalPlaces = $this->loadPricingDecimalPlaces();
    }

    public function overviewProjectSelector(Schema $schema): Schema
    {
        return $schema->components([Select::make('overviewProjectSelection')->label('Árprojektek')->inlineLabel()->multiple()->maxItems(100)->searchable()->preload()
            ->options(fn () => $this->pricingProjectOptions->mapWithKeys(fn ($project) => [$project->id => $project->name.' — '.$project->season?->name])->all())
            ->live()->afterStateUpdated(fn ($state) => $this->selectPricingProjects($state ?? []))]);
    }

    public function supportsMultiplePricingProjects(): bool
    {
        return static::class === self::class;
    }

    public function selectPricingProjects(array $ids): void
    {
        abort_unless(static::canAccess(), 403);
        abort_if(count($ids) > ($this->supportsMultiplePricingProjects() ? 100 : 1), 422);
        foreach ($ids as $id) {
            abort_unless(is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0, 422);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        abort_if(array_diff($ids, $this->pricingProjectOptions->modelKeys()) !== [], 422);
        $this->clearPricingContextInteractions();
        $this->overviewProjectIds = $this->overviewProjectSelection = $ids;
        $this->pricingProjectId = count($ids) === 1 ? $ids[0] : null;
        unset($this->pricingSelectedProject);
        if ($this->supportsMultiplePricingProjects()) {
            AdminUiPreference::updateOrCreate(['user_id' => auth()->id(), 'preference_key' => 'pricing_product_overview_projects'],
                ['value' => ['ids' => $ids, 'archive' => $this->pricingArchive]]);
        }
        if (count($ids) === 1) {
            AdminUiPreference::updateOrCreate(['user_id' => auth()->id(), 'preference_key' => 'pricing_workspace_project_context'],
                ['value' => ['project_id' => $ids[0], 'archive' => $this->pricingArchive]]);
        }
        $this->refreshPricingContextTable();
    }

    public function selectPricingProject(mixed $id): void
    {
        $this->selectPricingProjects($id === null || $id === '' ? [] : [$id]);
    }

    public function setPricingArchive(bool $archive): void
    {
        $this->overviewProjectIds = $this->overviewProjectSelection = [];
        $this->setSinglePricingArchive($archive);
        $this->selectPricingProjects($this->pricingProjectId ? [$this->pricingProjectId] : []);
    }

    public function pricingWorkspaceIsEditable(): bool
    {
        return ! $this->pricingArchive && $this->overviewProjectIds !== [];
    }

    protected function scopePricingProjectContext(Builder $query): Builder
    {
        return $query->whereIn('pricing_project_id', $this->overviewProjectIds)->whereHas('pricingProject', fn ($project) => $this->pricingArchive
            ? $project->where('status', PricingProject::STATUS_CLOSED) : $project->openForPricing());
    }

    #[Computed]
    public function overviewSeasonContexts(): array
    {
        return app(PreviousSeasonRetailPriceService::class)->seasonContexts($this->pricingProjectOptions->whereIn('id', $this->overviewProjectIds)->pluck('season_id')->unique()->all());
    }

    #[Computed]
    public function overviewPriceDefinitions(): array
    {
        $columns = [];
        foreach ($this->overviewLists as $list) {
            $columns += app(PricingOverviewQuery::class)->columns($list, $this->overviewSeasonContexts);
        }

        return $columns;
    }

    #[Computed]
    public function overviewLists(): Collection
    {
        $rows = $this->scopePricingProjectContext(PricingCalculationRow::query());

        return PriceList::where(fn ($query) => $query->whereIn('id', (clone $rows)->select('price_list_id'))
            ->orWhere(fn ($outlet) => $outlet->where('type', 'outlet')->where('active', true)
                ->whereIn('source_retail_price_list_id', (clone $rows)->where('price_type', 'retail')->select('price_list_id'))))
            ->with('currency')->orderBy('code')->get();
    }

    protected function refreshPricingContextTable(): void
    {
        unset($this->overviewLists, $this->overviewSeasonContexts, $this->overviewPriceDefinitions);
        $this->pricingDecimalPlaces = $this->loadPricingDecimalPlaces();
        AdminResourceTable::forgetPersistedFilters($this);
        $this->tableFilters = $this->tableColumnSearches = [];
        $this->tableSearch = '';
        // The project union can add/remove price-list columns in the same request.
        $this->cachedDefaultTableColumnState = null;
        $this->resetTable();
    }

    public function pricingWorkspaceDescription(): string
    {
        return 'Végső áttekintés, árprojektenként/modellenként/színenként; több árprojekt együtt is kiválasztható. Az előző szezon árai a saját szezonhoz és azonos árlistához tartozó mentett árlistatételekből jönnek, a meglévő párosítással. Végleges országszorzó = végleges devizás kisker / átváltott HUF kisker. Végleges outlet kedvezmény = (1 − végleges outlet / végleges azonos pénznemű kisker) × 100. A bekerülési szorzó az adott ár HUF értéke / HUF bekerülési érték. Hiányzó adatnál nem helyettesítünk nullával vagy más pénznem árával.';
    }

    protected function pricingPreferencePrefix(): string
    {
        return 'pricing_product_overview';
    }

    protected function getHeaderActions(): array
    {
        return [$this->pricingDecimalPlacesAction()];
    }

    protected function pricingDecimalColumns(): array
    {
        $columns = ['purchase_price' => 'Beszerzési ár', 'previous_season_purchase_price' => 'Előző évi beszerzési ár', 'exchange_rate' => 'Beszerzési árfolyam',
            'shipping_cost_percent' => 'Szállítás %', 'customs_percent' => 'Vám %', 'final_price' => 'Bekerülési HUF'];
        foreach ($this->overviewPriceDefinitions as $name => $column) {
            if (! in_array($column['kind'], ['status', 'review', 'currency'], true)) {
                $columns[$name] = $column['label'];
            }
        }

        return $columns;
    }

    public function table(Table $table): Table
    {
        $query = $this->scopePricingProjectContext(PricingCalculationRow::query()->where('price_type', 'cost')->where('price_list_key', 0)
            ->whereHas('product', fn ($q) => $q->where('active', true))->with(['product.itemMainGroup', 'product.brand', 'color', 'supplier', 'purchaseCurrency', 'pricingProject.season']))
            ->select('pricing_calculation_rows.*');
        $columns = [TextColumn::make('pricingProject.name')->label('Árprojekt'), TextColumn::make('pricingProject.season.code')->label('Szezon'),
            TextColumn::make('product.model_code')->label('Modell kód'), TextColumn::make('product.name_hu')->label('Modell név'),
            TextColumn::make('product.exclusivity')->label('Exkluzivitás'),
            TextColumn::make('product.itemMainGroup.name')->label('Főcsoport'), TextColumn::make('product.catalog_group_name_hu')->label('Katalóguscsoport'),
            TextColumn::make('product.brand.name')->label('Márka'), TextColumn::make('color.name_hu')->label('Szín'),
            TextColumn::make('supplier.erp_partner_code')->label('Beszállító kód'), TextColumn::make('supplier.name')->label('Beszállító'),
            TextColumn::make('purchaseCurrency.code')->label('Beszerzési pénznem')];
        foreach (['purchase_price' => 'Beszerzési ár', 'exchange_rate' => 'Beszerzési árfolyam', 'shipping_cost_percent' => 'Szállítás %',
            'customs_percent' => 'Vám %', 'final_price' => 'Bekerülési HUF'] as $name => $label) {
            $columns[] = TextColumn::make($name)->label($label)->numeric()->alignEnd()
                ->formatStateUsing(fn ($state) => $this->formatPricingDecimal($state, $name));
        }
        $columns[] = TextColumn::make('previous_season_purchase_price')->label('Előző évi beszerzési ár')->numeric()->alignEnd()->placeholder('—')
            ->extraAttributes(['data-pricing-season-purchase-column' => true])
            ->formatStateUsing(fn ($state, PricingCalculationRow $record) => $this->formatPricingDecimal($state, 'previous_season_purchase_price')
                .(filled($record->previous_season_purchase_currency) ? ' '.$record->previous_season_purchase_currency : ''))
            ->tooltip('A párosított termék legolcsóbb aktív beszerzési ajánlata, az előző azonos típusú szezon árfolyamán összehasonlítva. Hiányzó vagy nem egyértelmű pár, illetve vegyes pénznemnél hiányzó árfolyam esetén nincs érték.');
        $columns[] = TextColumn::make('previous_season_purchase_currency')->label('Előző évi beszerzési ár pénzneme')
            ->extraAttributes(['data-pricing-season-purchase-column' => true])->toggleable(isToggledHiddenByDefault: true);
        $expressions = [];
        $history = [];
        foreach ($this->overviewPriceDefinitions as $name => $definition) {
            if ($definition['kind'] === 'previous_price') {
                $history[$name] = $definition;
            } else {
                $query->selectSub(clone $definition['query'], $name);
            }
            $expressions[$name] = $definition;
            $column = TextColumn::make($name)->label($definition['label'])->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: in_array($definition['kind'], ['status', 'review', 'currency'], true));
            if ($definition['kind'] === 'review') {
                $column->getStateUsing(fn ($record) => $record->{$name} === null ? null : (bool) $record->{$name})
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : ($state ? 'Igen' : 'Nem'))
                    ->color(fn ($state) => $state ? 'danger' : 'success');
            } elseif ($definition['kind'] === 'status') {
                $column->badge()->formatStateUsing(fn ($state) => match ($state) {
                    'calculated' => 'Kalkulált', 'reviewed' => 'Átnézett', 'approved' => 'Jóváhagyott',
                    'modified_approved' => 'Módosított jóváhagyott', 'approved_round_2' => '2. körös jóváhagyott',
                    'approved_round_3' => '3. körös jóváhagyott', default => $state,
                });
            } elseif ($definition['kind'] === 'target_purchase_price') {
                $query->selectSub(clone $definition['purchase_query'], $name.'_original');
                $column->numeric()->alignEnd()
                    ->formatStateUsing(fn ($state, PricingCalculationRow $record) => $this->formatPricingDecimal($state, $name, 4)
                        .(filled($record->{$name.'_currency'}) ? ' '.$record->{$name.'_currency'} : ''))
                    ->color(fn (PricingCalculationRow $record) => $record->{$name} !== null && $record->{$name.'_original'} !== null
                        && (float) $record->{$name} < (float) $record->{$name.'_original'} ? 'danger' : null)
                    ->tooltip('A HUF kiskerárhoz tartozó cél beszerzési ár, a mentett beszerzési ár pénznemében. A lealkudandó árat piros jelöli.');
            } elseif ($definition['kind'] !== 'currency') {
                $column->numeric()->alignEnd()->formatStateUsing(fn ($state) => $this->formatPricingDecimal($state, $name, $definition['kind'] === 'country_multiplier' ? 6 : 2)
                    .($state !== null && $definition['kind'] === 'outlet_discount' ? ' %' : ''));
                if ($definition['kind'] === 'previous_price') {
                    $column->tooltip('Azonos árlista korábbi mentett ára; saját szezon szerinti termékpárosítás. Hiány esetén még egy korábbi azonos típusú szezon, kézi párosításnál nincs tartalék keresés.');
                }
            }
            if ($parameter = $definition['comparison_parameter'] ?? null) {
                $comparisonColor = fn (PricingCalculationRow $record) => PricingMultiplierComparison::color($record->{$name}, $record->{$parameter});
                $column->color($comparisonColor)->iconColor($comparisonColor)
                    ->icon(fn (PricingCalculationRow $record) => PricingMultiplierComparison::icon($record->{$name}, $record->{$parameter}))
                    ->extraAttributes(['data-admin-export-color' => true], merge: true)
                    ->tooltip(fn (PricingCalculationRow $record) => 'Végleges szorzó: '.$this->formatPricingDecimal($record->{$name}, $name, 6)
                        .'; mentett kalkulációs paraméter: '.$this->formatPricingDecimal($record->{$parameter}, $parameter, 6)
                        .'. Piros/lefelé: kisebb, zöld/felfelé: nagyobb a paraméternél. Egyezés vagy hiányzó adat esetén nincs jelölés.');
            }
            if ($definition['kind'] === 'price') {
                $column->extraHeaderAttributes(['data-pricing-final-price' => true], merge: true)
                    ->extraCellAttributes(['data-pricing-final-price' => true], merge: true)
                    ->extraAttributes(['data-admin-export-fill' => 'FEF3C7'], merge: true);
            }
            $columns[] = $column;
        }
        $table->modifyQueryUsing(fn (Builder $query): Builder => PricingHistoricalColumns::configure($query, $this, purchasePrices: true, additionalColumns: $history));
        if (static::class === self::class) {
            $columns[] = PricingGrid::operationsColumn();
        }
        $table = AdminResourceTable::configure($table->query($query)->columns($columns)->recordActions([])->recordAction(null)->recordUrl(null)
            ->recordClasses(fn (PricingCalculationRow $record) => ['pricing-needs-attention' => $this->overviewNeedsAttention($record)])
            ->reorderableColumns()->defaultSort('product_id')->defaultPaginationPageOption(100)
            ->paginationPageOptions([50, 100, 250, 500, 'all']), PricingCalculationRow::class, withViewAction: false);
        foreach ($expressions as $name => $definition) {
            $expression = $definition['query'];
            $table->getColumn($name)->sortable(query: fn ($query, string $direction) => $query->orderBy(clone $expression, $direction))
                ->searchable(query: fn ($query, string $search) => $query->whereRaw('CAST(('.$expression->toSql().') AS CHAR) LIKE ?',
                    [...$expression->getBindings(), '%'.str_replace(',', '.', $search).'%']), isIndividual: true);
        }

        // The overview's base records are costs, but status/review filters concern
        // all the prices displayed across that product/color row.
        $priceState = fn () => DB::table('pricing_calculation_rows as overview_state')
            ->whereColumn('overview_state.pricing_project_id', 'pricing_calculation_rows.pricing_project_id')
            ->whereColumn('overview_state.product_id', 'pricing_calculation_rows.product_id')
            ->whereColumn('overview_state.color_key', 'pricing_calculation_rows.color_key')
            ->whereIn('overview_state.price_list_id', $this->overviewLists->pluck('id'))->selectRaw('1');
        $table->pushFilters([
            SelectFilter::make('common_status')->label('Árak státusza')->multiple()->options([
                'calculated' => 'Kalkulált', 'reviewed' => 'Átnézett', 'approved' => 'Jóváhagyott',
                'modified_approved' => 'Módosított jóváhagyott', 'approved_round_2' => '2. körös jóváhagyott', 'approved_round_3' => '3. körös jóváhagyott',
            ])->query(fn ($query, array $data) => empty($data['values']) ? $query
                : $query->whereExists($priceState()->whereIn('overview_state.status', $data['values']))),
            TernaryFilter::make('requires_review')->label('Bármely ár felülvizsgálandó')->queries(
                true: fn ($query) => $query->where(fn ($q) => $q->where('requires_review', true)->orWhereExists($priceState()->where('overview_state.requires_review', true))),
                false: fn ($query) => $query->where('requires_review', false)->whereNotExists($priceState()->where('overview_state.requires_review', true)),
                blank: fn ($query) => $query,
            ),
        ]);

        return $table;
    }

    public function overviewNeedsAttention(PricingCalculationRow $record): bool
    {
        if ($record->needsPricingAttention()) {
            return true;
        }
        foreach ($this->overviewLists as $list) {
            $prefix = 'overview_'.$list->id.'_';
            if ($record->{$prefix.'price'} !== null && ($record->{$prefix.'review'} || (float) $record->{$prefix.'price'} <= 0
                || ! in_array($record->{$prefix.'status'}, ['approved', 'modified_approved', 'approved_round_2', 'approved_round_3'], true))) {
                return true;
            }
        }

        return false;
    }
}

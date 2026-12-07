<?php

namespace App\Filament\Support;

use App\Exports\AdminTableExport;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerUser;
use App\Models\PricingCalculationRow;
use App\Models\PricingParameter;
use App\Models\Translation;
use App\Models\User;
use App\Services\Pricing\DistributorComparison;
use App\Services\Pricing\OutletComparison;
use App\Services\Pricing\PreviousSeasonRetailPriceService;
use App\Services\Pricing\RetailSeasonPurchasePriceComparison;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class AdminResourceTable
{
    /**
     * @param  class-string<Model>  $modelClass
     */
    public static function configure(
        Table $table,
        string $modelClass,
        bool $withViewAction = true,
    ): Table {
        if ($modelClass === PricingCalculationRow::class) {
            $columns = $table->getColumns();
            if (isset($columns['product.itemMainGroup.name'])) {
                $columns['product.itemMainGroup.name']->getStateUsing(fn (PricingCalculationRow $record) => $record->product?->itemMainGroup?->codeAndName('-'));
                if (! isset($columns['product.itemMainGroup.code'])) {
                    $ordered = [];
                    foreach ($columns as $name => $column) {
                        if ($name === 'product.itemMainGroup.name') {
                            $ordered[] = TextColumn::make('product.itemMainGroup.code')->label('Főcsoport kód');
                        }
                        $ordered[] = $column;
                    }
                    $table->columns($ordered);
                }
            }
            // Shared by every model-level pricing list, including the overview
            // and the project's calculation-row relation manager.
            $columns = $table->getColumns();
            $ordered = [];
            foreach ($columns as $name => $column) {
                $ordered[] = $column;
                if ($name === 'product.catalog_group_name_hu') {
                    foreach (['catalog_group_sort' => 'Katalóguscsoport sorrend', 'catalog_sort' => 'Katalógus sorrend'] as $field => $label) {
                        if (! isset($columns['product.'.$field])) {
                            $ordered[] = TextColumn::make('product.'.$field)->label($label)->numeric(decimalPlaces: 0)->alignEnd();
                        }
                    }
                }
            }
            $table->columns($ordered);
        }
        AdminTableFilters::configure($table, $modelClass);
        if ($modelClass === PricingCalculationRow::class) {
            PricingWorkflowFilter::configure($table);
        }
        self::configureColumnManager($table);

        foreach ($table->getColumns() as $column) {
            self::configureColumn($column, $modelClass);
        }

        if ($modelClass === PricingCalculationRow::class && method_exists($table->getLivewire(), 'capturePricingVisibleRows')) {
            $table->extraAttributes(function ($livewire): array {
                $livewire->capturePricingVisibleRows();

                return [];
            }, merge: true);
            foreach ($table->getColumns() as $column) {
                $name = $column->getName();
                $column->extraHeaderAttributes(['data-pricing-column' => $name], merge: true)
                    ->extraCellAttributes(fn (PricingCalculationRow $record, $livewire): array => [
                        'wire:partial' => $livewire->pricingCellPartialName($record->id, $name),
                        'data-pricing-column' => $name,
                    ], merge: true);
            }
        }

        if ($withViewAction && (! $table->hasAction('view'))) {
            $table->recordActions([
                ViewAction::make(),
                ...$table->getRecordActions(),
            ]);
        }

        if (! $table->hasAction('exportExcel')) {
            $tableName = (new $modelClass)->getTable();

            $table->pushHeaderActions([
                Action::make('exportExcel')
                    ->label('Exportálás Excelbe')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(function (HasTable $livewire) use ($tableName) {
                        // Read the current table at click time: the column manager
                        // applies both visibility and ordering after configuration.
                        $columns = array_values(array_filter($livewire->getTable()->getVisibleColumns(),
                            fn (Column $column): bool => $column->getName() !== 'pricing_operations'));
                        if ($columns === []) {
                            Notification::make()->warning()->title('Nincs exportálható oszlop')
                                ->body('Kapcsolj be legalább egy adatoszlopot az oszlopválasztóban.')->send();

                            return null;
                        }
                        $query = $livewire->getTableQueryForExport();

                        foreach ($columns as $column) {
                            $column->applyRelationshipAggregates($query);
                            $column->applyEagerLoading($query);
                        }

                        return Excel::download(
                            new AdminTableExport(
                                $query,
                                $columns,
                                columnFormats: method_exists($livewire, 'pricingDecimalExportFormats')
                                    ? $livewire->pricingDecimalExportFormats($columns) : [],
                            ),
                            $tableName.'-'.now()->format('Ymd-His').'.xlsx',
                        );
                    }),
            ]);
        }

        return $table;
    }

    /** Rebuild dynamic columns/queries without Filament resetTable() clearing the filters. */
    public static function refreshPreservingState(HasTable $livewire): void
    {
        if (method_exists($livewire, 'pricingMultiplierAverages')) {
            unset($livewire->pricingMultiplierAverages);
        }
        $livewire->bootedInteractsWithTable();
        $livewire->flushCachedTableRecords();
    }

    /** A deliberate project/currency change must not reload the previous context's filters. */
    public static function forgetPersistedFilters(HasTable $livewire): void
    {
        session()->forget([$livewire->getTableFiltersSessionKey(), $livewire->getTableSearchSessionKey(),
            $livewire->getTableColumnSearchesSessionKey()]);
    }

    public static function configureColumnManager(Table $table): Table
    {
        return $table->columnManagerColumns(1)
            ->columnManagerWidth(Width::Small)
            ->extraAttributes(['data-compact-column-manager' => 'true'], merge: true)
            ->columnManagerApplyAction(
                fn (Action $action): Action => $action->alpineClickHandler('await applyTableColumnManager(); if (! error) close()'),
            );
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private static function configureColumn(Column $column, string $modelClass): void
    {
        if ($modelClass === PricingCalculationRow::class && $column->getName() === 'pricing_operations') {
            $column->sortable(false)->searchable(false)->toggleable();

            return;
        }

        if (! $column->isToggleable()) {
            $column->toggleable();
        }

        $column
            ->sortable()
            ->searchable(isIndividual: true);

        if ($modelClass === PricingCalculationRow::class && $column->getName() === 'product.itemMainGroup.name') {
            $column->searchable(query: fn (Builder $query, string $search) => $query->whereHas('product.itemMainGroup',
                fn (Builder $group) => $group->where(fn (Builder $fields) => $fields
                    ->where('code', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%'))), isIndividual: true);
        }

        if ($modelClass === PricingCalculationRow::class && ($column->getExtraAttributes()['data-pricing-season-purchase-column'] ?? false)) {
            $projection = fn ($livewire) => method_exists($livewire, 'overviewSeasonContexts')
                ? app(RetailSeasonPurchasePriceComparison::class)->fieldQueryForContexts($column->getName(), $livewire->overviewSeasonContexts)
                : app(RetailSeasonPurchasePriceComparison::class)->fieldQuery($column->getName(), $livewire->pricingSelectedProject?->season_id);
            $column->sortable(query: fn (Builder $query, string $direction, $livewire) => $query->orderBy($projection($livewire), $direction))
                ->searchable(query: function (Builder $query, string $search, $livewire) use ($projection): Builder {
                    $value = $projection($livewire);

                    return $query->whereRaw('CAST(('.$value->toSql().') AS CHAR) LIKE ?', [...$value->getBindings(), '%'.str_replace(',', '.', $search).'%']);
                }, isIndividual: true);

            return;
        }

        if ($modelClass === PricingParameter::class && $column->getName() === 'itemMainGroup.name') {
            $column->searchable(query: fn (Builder $query, string $search) => $query->whereHas('itemMainGroup',
                fn (Builder $group) => $group->where(fn (Builder $fields) => $fields
                    ->where('code', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%'))), isIndividual: true);
        }

        if ($modelClass === PricingCalculationRow::class && ($column->getExtraAttributes()['data-pricing-outlet-column'] ?? false)) {
            $expression = OutletComparison::sql($column->getName());
            $column->alignEnd()->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw('('.$expression.') '.($direction === 'desc' ? 'desc' : 'asc')))
                ->searchable(query: fn (Builder $query, string $search) => $query->whereRaw('CAST(('.$expression.') AS CHAR) LIKE ?', ['%'.str_replace(',', '.', $search).'%']), isIndividual: true);

            return;
        }

        if ($modelClass === PricingCalculationRow::class && ($column->getExtraAttributes()['data-pricing-distributor-column'] ?? false)) {
            $expression = fn ($livewire) => DistributorComparison::sql($column->getName(), $livewire->selectedDistributorPriceList?->id, $livewire->wholesaleVatPercent());
            $column->alignEnd()->sortable(query: fn (Builder $query, string $direction, $livewire) => $query
                ->orderByRaw('('.$expression($livewire).') '.($direction === 'desc' ? 'desc' : 'asc')))
                ->searchable(query: fn (Builder $query, string $search, $livewire) => $query->whereRaw(
                    'CAST(('.$expression($livewire).') AS CHAR) LIKE ?', ['%'.str_replace(',', '.', $search).'%']), isIndividual: true);

            return;
        }

        if ($modelClass === PricingCalculationRow::class && in_array($column->getName(), [
            'purchase_price', 'exchange_rate', 'shipping_cost_percent', 'customs_percent', 'candidate_count',
            'base_price', 'multiplier', 'calculation_multiplier', 'unrounded_price',
            'calculated_price', 'manual_price', 'retained_price', 'final_price', 'target_purchase_price',
            'source_retail_price', 'retail_exchange_rate', 'previous_season_price', 'cost_based_multiplier', 'wholesale_multiplier', 'net_net_multiplier',
        ], true)) {
            // Filament applies the alignment to the header, cell content and editable input.
            $column->alignEnd();
        }

        if ($modelClass === PricingCalculationRow::class && $column->getName() === 'previous_season_price') {
            $column->sortable(query: fn (Builder $query, string $direction, $livewire): Builder => $query->orderBy(
                app(PreviousSeasonRetailPriceService::class)->priceQuery($livewire->pricingSelectedProject?->season_id), $direction,
            ))->searchable(query: function (Builder $query, string $search, $livewire): Builder {
                $priceQuery = app(PreviousSeasonRetailPriceService::class)->priceQuery($livewire->pricingSelectedProject?->season_id);

                return $query->whereRaw('CAST(('.$priceQuery->toSql().') AS CHAR) LIKE ?',
                    [...$priceQuery->getBindings(), '%'.str_replace(',', '.', $search).'%']);
            }, isIndividual: true);
        }

        if ($modelClass === PricingCalculationRow::class && in_array($column->getName(), ['wholesale_multiplier', 'net_net_multiplier'], true)) {
            $expression = fn ($livewire) => $column->getName() === 'wholesale_multiplier'
                ? PricingCalculationRow::WHOLESALE_MULTIPLIER_SQL : PricingCalculationRow::netNetMultiplierSql($livewire->wholesaleVatPercent());
            $column->sortable(query: fn (Builder $query, string $direction, $livewire) => $query->orderByRaw(
                '('.$expression($livewire).') '.($direction === 'desc' ? 'desc' : 'asc')))
                ->searchable(query: fn (Builder $query, string $search, $livewire) => $query->whereRaw(
                    'CAST(ROUND(('.$expression($livewire).'), 6) AS CHAR) LIKE ?', ['%'.str_replace(',', '.', $search).'%']), isIndividual: true);
        }

        if ($modelClass === Order::class) {
            self::configureOrderTotalColumn($column);
        }

        if ($modelClass === OrderItem::class) {
            self::configureOrderItemCalculatedColumn($column);
        }

        if (($modelClass === PricingCalculationRow::class)
            && (($column->getName() === 'calculation_multiplier')
                || ($column->getName() === 'target_purchase_price')
                || ($column->getName() === 'cost_based_multiplier')
                || (($column->getName() === 'multiplier')
                    && ($column->getExtraAttributes()['data-pricing-derived-multiplier'] ?? false)))) {
            $expression = match ($column->getName()) {
                'calculation_multiplier' => 'multiplier',
                'target_purchase_price' => PricingCalculationRow::targetPurchasePriceSql(),
                'cost_based_multiplier' => PricingCalculationRow::costBasedMultiplierSql(),
                default => PricingCalculationRow::EFFECTIVE_MULTIPLIER_SQL,
            };
            $column
                ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw(
                    $expression.' '.($direction === 'desc' ? 'desc' : 'asc'),
                ))
                ->searchable(
                    query: fn (Builder $query, string $search): Builder => $query->whereRaw(
                        'CAST(ROUND(('.$expression.'), 6) AS CHAR) LIKE ?',
                        ['%'.str_replace(',', '.', $search).'%'],
                    ),
                    isIndividual: true,
                );
        }

        if ($modelClass === Partner::class && $column->getName() === 'salesRepresentative.name') {
            // Alias the self-referencing relation so the subquery correlates to the outer partner.
            $column->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                DB::table('partners as partner_sales_representatives')
                    ->select('partner_sales_representatives.name')
                    ->whereColumn('partner_sales_representatives.erp_partner_code', 'partners.sales_rep_erp_partner_code')
                    ->limit(1),
                $direction,
            ));
        }

        if ($modelClass === PartnerAddress::class && $column->getName() === 'orderTypes.code') {
            $column->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                DB::table('order_types')->selectRaw('MIN(order_types.code)')
                    ->join('partner_address_order_type', 'partner_address_order_type.order_type_id', '=', 'order_types.id')
                    ->whereColumn('partner_address_order_type.partner_address_id', 'partner_addresses.id'),
                $direction,
            ));
        }

        if ($modelClass === PartnerUser::class) {
            self::configureCountColumn($column);
        }

        if (($modelClass === User::class) && ($column->getName() === 'roles.name')) {
            $column->sortable(
                query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                    self::userRoleNameSubquery(),
                    $direction,
                ),
            );
        }

        if (($modelClass === Translation::class) && ($column->getName() === 'original_value')) {
            self::configureTranslationOriginalValueColumn($column);
        }
    }

    private static function configureOrderTotalColumn(Column $column): void
    {
        $subquery = match ($column->getName()) {
            'total_ordered_units' => fn (): QueryBuilder => self::orderTotalSubquery('order_items.quantity'),
            'total_effective_quantity' => fn (): QueryBuilder => self::orderEffectiveQuantitySubquery(),
            'total_value' => fn (): QueryBuilder => self::orderTotalSubquery('order_items.line_total'),
            default => null,
        };

        if ($subquery === null) {
            return;
        }

        $column
            ->sortable(
                query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                    $subquery(),
                    $direction,
                ),
            )
            ->searchable(
                query: function (Builder $query, string $search) use ($subquery): Builder {
                    if (! is_numeric($search)) {
                        return $query->whereRaw('1 = 0');
                    }

                    return $query->where($subquery(), '=', $search);
                },
                isIndividual: true,
            );
    }

    private static function configureCountColumn(Column $column): void
    {
        $relationship = match ($column->getName()) {
            'addresses_count' => 'addresses',
            'partners_count' => 'partners',
            default => null,
        };

        if ($relationship === null) {
            return;
        }

        $column->searchable(
            query: function (Builder $query, string $search) use ($relationship): Builder {
                if (! ctype_digit($search)) {
                    return $query->whereRaw('1 = 0');
                }

                return $query->has($relationship, '=', (int) $search);
            },
            isIndividual: true,
        );
    }

    private static function configureOrderItemCalculatedColumn(Column $column): void
    {
        $subquery = match ($column->getName()) {
            'assortment_content' => fn (): QueryBuilder => self::assortmentContentSubquery(),
            'effective_quantity' => fn (): QueryBuilder => self::orderItemEffectiveQuantitySubquery(),
            default => null,
        };

        if ($subquery === null) {
            return;
        }

        $column
            ->sortable(
                query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                    $subquery(),
                    $direction,
                ),
            )
            ->searchable(
                query: function (Builder $query, string $search) use ($subquery): Builder {
                    if (! is_numeric($search)) {
                        return $query->whereRaw('1 = 0');
                    }

                    return $query->where($subquery(), '=', $search);
                },
                isIndividual: true,
            );
    }

    private static function configureTranslationOriginalValueColumn(Column $column): void
    {
        $expression = <<<'SQL'
CASE translations.entity
    WHEN 'brand' THEN (SELECT brands.name FROM brands WHERE brands.code = translations.entity_code LIMIT 1)
    WHEN 'currency' THEN (SELECT currencies.name FROM currencies WHERE currencies.code = translations.entity_code LIMIT 1)
    WHEN 'item_main_group' THEN (SELECT item_main_groups.name FROM item_main_groups WHERE item_main_groups.code = translations.entity_code LIMIT 1)
    WHEN 'language' THEN (SELECT languages.name FROM languages WHERE languages.code = translations.entity_code LIMIT 1)
    WHEN 'order_sheet_type' THEN (SELECT order_sheet_types.name FROM order_sheet_types WHERE order_sheet_types.code = translations.entity_code LIMIT 1)
    WHEN 'season' THEN (SELECT seasons.name FROM seasons WHERE seasons.code = translations.entity_code LIMIT 1)
END
SQL;

        $column
            ->sortable(
                query: fn (Builder $query, string $direction): Builder => $query->orderByRaw(
                    "{$expression} ".($direction === 'desc' ? 'desc' : 'asc'),
                ),
            )
            ->searchable(
                query: fn (Builder $query, string $search): Builder => $query->whereRaw(
                    "{$expression} LIKE ?",
                    ["%{$search}%"],
                ),
                isIndividual: true,
            );
    }

    private static function orderTotalSubquery(string $expression): QueryBuilder
    {
        return DB::table('order_items')
            ->selectRaw("COALESCE(SUM({$expression}), 0)")
            ->whereColumn('order_items.order_id', 'orders.id');
    }

    private static function orderEffectiveQuantitySubquery(): QueryBuilder
    {
        return DB::table('order_items')
            ->selectRaw(<<<'SQL'
COALESCE(SUM(
    order_items.quantity * COALESCE(
        NULLIF((
            SELECT SUM(item_assortments.quantity)
            FROM item_assortments
            WHERE item_assortments.assortment_sku_id = order_items.sku_id
        ), 0),
        1
    )
), 0)
SQL)
            ->whereColumn('order_items.order_id', 'orders.id');
    }

    private static function assortmentContentSubquery(): QueryBuilder
    {
        return DB::table('item_assortments')
            ->selectRaw('COALESCE(SUM(item_assortments.quantity), 0)')
            ->whereColumn('item_assortments.assortment_sku_id', 'order_items.sku_id');
    }

    private static function userRoleNameSubquery(): QueryBuilder
    {
        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->selectRaw('MIN(roles.name)')
            ->whereColumn('model_has_roles.model_id', 'users.id')
            ->where('model_has_roles.model_type', User::class);
    }

    private static function orderItemEffectiveQuantitySubquery(): QueryBuilder
    {
        return DB::table('item_assortments')
            ->selectRaw(<<<'SQL'
order_items.quantity * COALESCE(
    NULLIF(SUM(item_assortments.quantity), 0),
    1
)
SQL)
            ->whereColumn('item_assortments.assortment_sku_id', 'order_items.sku_id');
    }
}

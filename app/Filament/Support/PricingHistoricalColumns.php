<?php

namespace App\Filament\Support;

use App\Services\Pricing\PreviousSeasonRetailPriceService;
use App\Services\Pricing\RetailSeasonPurchasePriceComparison;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class PricingHistoricalColumns
{
    private const PURCHASE_DEPENDENCIES = [
        'current_season_purchase_price' => ['current_season_purchase_price', 'current_season_purchase_currency'],
        'current_season_purchase_currency' => ['current_season_purchase_currency'],
        'previous_season_purchase_price' => ['previous_season_purchase_price', 'previous_season_purchase_currency'],
        'previous_season_purchase_currency' => ['previous_season_purchase_currency'],
    ];

    /** Add projections only when real records are requested, never for counts/averages. */
    public static function configure(Builder $query, HasTable $livewire, bool $retailPrice = false, bool $purchasePrices = false, array $additionalColumns = []): Builder
    {
        $model = $query->getModel();
        $query->beforeQuery(function (QueryBuilder $base) use ($livewire, $model, $retailPrice, $purchasePrices, $additionalColumns): void {
            if ($base->aggregate !== null || ! array_filter($base->columns ?? ['*'],
                fn ($column): bool => is_string($column) && in_array($column, ['*', 'pricing_calculation_rows.*'], true))) {
                return;
            }
            $dependencies = ($retailPrice ? ['previous_season_price' => ['previous_season_price']] : [])
                + ($purchasePrices ? self::PURCHASE_DEPENDENCIES : []);
            foreach ($additionalColumns as $name => $definition) {
                $dependencies[$name] = [$name];
            }
            $fields = self::requiredFields($livewire, $dependencies);
            if ($fields === []) {
                return;
            }
            $base->columns = array_map(fn ($column) => $column === '*' ? 'pricing_calculation_rows.*' : $column,
                $base->columns ?? ['pricing_calculation_rows.*']);
            $projection = $model->newQueryWithoutScopes()->setQuery($base);
            $seasonId = $livewire->pricingSelectedProject?->season_id;
            if (in_array('previous_season_price', $fields, true)) {
                app(PreviousSeasonRetailPriceService::class)->addColumns($projection, $seasonId);
            }
            $purchaseFields = array_values(array_intersect($fields, array_keys(RetailSeasonPurchasePriceComparison::FIELDS)));
            if ($purchaseFields !== []) {
                $comparison = app(RetailSeasonPurchasePriceComparison::class);
                if (method_exists($livewire, 'overviewSeasonContexts')) {
                    foreach ($purchaseFields as $field) {
                        $projection->selectSub($comparison->fieldQueryForContexts($field, $livewire->overviewSeasonContexts), $field);
                    }
                } else {
                    $comparison->addColumns($projection, $seasonId, $purchaseFields);
                }
            }
            foreach (array_intersect($fields, array_keys($additionalColumns)) as $field) {
                $projection->selectSub(clone $additionalColumns[$field]['query'], $field);
            }
        });

        return $query;
    }

    private static function requiredFields(HasTable $livewire, array $dependencies): array
    {
        $table = $livewire->getTable();
        $searches = $livewire->getTableColumnSearches();
        $sort = $livewire->getTableSortColumn();
        $globalSearch = filled($livewire->getTableSearch());
        $fields = [];
        foreach ($dependencies as $name => $required) {
            $column = $table->getColumn($name);
            if (! $column || ! $column->isVisible()) {
                continue;
            }
            if (! $column->isToggledHidden() || filled($searches[$name] ?? null) || $sort === $name
                || ($globalSearch && $column->isGloballySearchable())) {
                $fields = [...$fields, ...$required];
            }
        }

        return array_values(array_unique($fields));
    }
}

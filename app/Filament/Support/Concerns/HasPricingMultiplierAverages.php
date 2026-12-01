<?php

namespace App\Filament\Support\Concerns;

use App\Models\PricingCalculationRow;
use App\Services\Pricing\PricingMultiplierAverage;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

trait HasPricingMultiplierAverages
{
    // Keep asynchronous display requests separate from Filament bulk-action
    // selection, so a delayed average response cannot change a pending action.
    #[Locked]
    public array $pricingAverageSelectedIds = [];

    #[Locked]
    public array $pricingAverageDeselectedIds = [];

    #[Locked]
    public bool $pricingAverageSelectAll = false;

    #[Computed]
    public function pricingMultiplierAverages(): array
    {
        $metrics = $this->pricingMultiplierExpressions();
        $active = array_filter($metrics);
        $empty = array_fill_keys(array_keys($metrics), null);
        $total = $this->getTable()->getQuery();
        // Price list is a working context, not a product/status search. Keep it
        // for the baseline too; never escape the table's project/currency scope.
        $listFilter = $this->getTable()->getFilter('price_list_id');
        if ($listFilter) {
            $state = $this->tableFilters['price_list_id'] ?? [];
            $total = $listFilter->applyToBaseQuery($total, $state);
            $total = $listFilter->apply($total, $state);
        }
        $filtered = $this->getFilteredTableQuery();
        $selected = clone $filtered;
        $this->pricingAverageSelectAll
            ? $selected->whereKeyNot($this->pricingAverageDeselectedIds)
            : $selected->whereKey($this->pricingAverageSelectedIds);

        return [
            'total' => array_replace($empty, PricingMultiplierAverage::calculateMany($total, $active)),
            'filtered' => array_replace($empty, PricingMultiplierAverage::calculateMany($filtered, $active)),
            'selected' => ! $this->pricingAverageSelectAll && ! $this->pricingAverageSelectedIds ? $empty
                : array_replace($empty, PricingMultiplierAverage::calculateMany($selected, $active)),
        ];
    }

    public function pricingMultiplierHeaderAttributes(string $metric): array
    {
        $values = $this->pricingMultiplierAverages;
        $format = fn ($value) => $value === null ? '-' : number_format($value, 2, ',', ' ');

        return [
            'data-pricing-average-multiplier' => 'Átlag: '.$format($values['filtered'][$metric] ?? null),
            'data-pricing-average-total' => 'Teljes: '.$format($values['total'][$metric] ?? null),
            'data-pricing-average-filtered' => 'Szűrt: '.$format($values['filtered'][$metric] ?? null),
            'data-pricing-average-selected' => 'Kijelölt: '.$format($values['selected'][$metric] ?? null),
            'aria-description' => 'Értékkel súlyozott szorzók (osztandók összege / osztók összege): teljes lista, teljes szűrt találati halmaz, szűrésen belüli kijelölt sorok. Az árprojekt, pénznem és árlista kiválasztása mindháromra érvényes. Nem lapátlag.',
        ];
    }

    #[Renderless]
    public function syncPricingAverageSelection(array $selected, array $deselected, bool $all): array
    {
        abort_unless(static::canAccess(), 403);
        Gate::authorize('viewAny', PricingCalculationRow::class);
        validator(compact('selected', 'deselected'), [
            'selected' => 'array|max:10000', 'selected.*' => 'integer|min:1',
            'deselected' => 'array|max:10000', 'deselected.*' => 'integer|min:1',
        ])->validate();
        $this->pricingAverageSelectedIds = array_values(array_unique($selected));
        $this->pricingAverageDeselectedIds = array_values(array_unique($deselected));
        $this->pricingAverageSelectAll = $all;
        unset($this->pricingMultiplierAverages, $this->averageRetailMultiplier, $this->averageCostBasedMultiplier,
            $this->averageNetNetMultiplier, $this->averageDistributorNetNetMultiplier);
        $headers = [];
        foreach ($this->getTable()->getVisibleColumns() as $name => $column) {
            $attributes = $column->getExtraHeaderAttributes();
            if (isset($attributes['data-pricing-average-total'])) {
                $headers[$name] = $attributes;
            }
        }

        return ['componentId' => $this->getId(), 'headers' => $headers];
    }

    protected function resetPricingAverageSelection(): void
    {
        $this->pricingAverageSelectedIds = $this->pricingAverageDeselectedIds = [];
        $this->pricingAverageSelectAll = false;
        unset($this->pricingMultiplierAverages);
    }
}

<?php

namespace App\Services\Pricing;

use App\Models\PricingCalculationRow;
use Closure;

/** Read-only input memoization, limited to one locked product calculation, never across saves/requests. */
class PricingOperationCache
{
    private ?array $values = null;

    public function run(Closure $operation): mixed
    {
        $previous = $this->values;
        $this->values = [];
        try {
            return $operation();
        } finally {
            $this->values = $previous;
        }
    }

    public function remember(string $key, Closure $read): mixed
    {
        if ($this->values === null) {
            return $read();
        }
        if (! array_key_exists($key, $this->values)) {
            $this->values[$key] = $read();
        }

        return $this->values[$key];
    }

    public function loadReferences(PricingCalculationRow $row): void
    {
        if ($this->values === null) {
            return;
        }
        foreach (['pricingProject' => 'pricing_project_id', 'product' => 'product_id', 'supplier' => 'supplier_id',
            'currency' => 'currency_id', 'priceList' => 'price_list_id'] as $relation => $foreignKey) {
            $value = $this->remember('reference:'.$relation.':'.$row->{$foreignKey}, function () use ($row, $relation) {
                $row->loadMissing($relation);

                return $row->getRelation($relation);
            });
            $row->setRelation($relation, $value);
        }
    }
}

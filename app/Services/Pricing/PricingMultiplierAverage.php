<?php

namespace App\Services\Pricing;

use Illuminate\Database\Eloquent\Builder;

class PricingMultiplierAverage
{
    /** Sum of dividends / sum of divisors, using exactly the same valid rows for both. */
    public static function calculate(Builder $filteredQuery, string $numeratorSql, string $denominatorSql): ?float
    {
        return self::calculateMany($filteredQuery, ['value' => [$numeratorSql, $denominatorSql]])['value'];
    }

    /** All metrics in one aggregate query, with identical valid input pairs per metric. */
    public static function calculateMany(Builder $query, array $metrics): array
    {
        $inputs = (clone $query)->reorder()->select([]);
        $aggregates = [];
        foreach (array_values($metrics) as $index => [$numerator, $denominator]) {
            $inputs->selectRaw('('.$numerator.') AS n'.$index.', ('.$denominator.') AS d'.$index);
            $valid = 'n'.$index.' IS NOT NULL AND d'.$index.' > 0';
            $aggregates[] = '1.0 * SUM(CASE WHEN '.$valid.' THEN n'.$index.' END)'
                .' / NULLIF(SUM(CASE WHEN '.$valid.' THEN d'.$index.' END), 0) AS m'.$index;
        }
        if (! $aggregates) {
            return [];
        }
        $result = $query->getConnection()->query()->fromSub($inputs->toBase(), 'pricing_average_inputs')
            ->selectRaw(implode(', ', $aggregates))->first();
        $averages = [];
        foreach (array_keys($metrics) as $index => $key) {
            $value = $result->{'m'.$index} ?? null;
            $averages[$key] = $value === null ? null : (float) $value;
        }

        return $averages;
    }
}

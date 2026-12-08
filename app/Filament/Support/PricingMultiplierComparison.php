<?php

namespace App\Filament\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class PricingMultiplierComparison
{
    public static function direction(mixed $actual, mixed $parameter): ?string
    {
        if (! is_numeric($actual) || ! is_numeric($parameter)
            || ! is_finite((float) $actual) || ! is_finite((float) $parameter) || (float) $parameter <= 0) {
            return null;
        }

        // Parameters are stored to six decimals. Ignore SQL division artefacts
        // beyond that precision, independently of personal display decimals.
        $comparison = BigDecimal::of((string) $actual)->toScale(6, RoundingMode::HALF_UP)
            ->compareTo(BigDecimal::of((string) $parameter)->toScale(6, RoundingMode::HALF_UP));

        return match ($comparison) {
            -1 => 'down',
            1 => 'up',
            default => null,
        };
    }

    public static function color(mixed $actual, mixed $parameter): ?string
    {
        return match (self::direction($actual, $parameter)) {
            'down' => 'danger',
            'up' => 'success',
            default => null,
        };
    }

    public static function icon(mixed $actual, mixed $parameter): ?string
    {
        return match (self::direction($actual, $parameter)) {
            'down' => 'heroicon-o-arrow-down',
            'up' => 'heroicon-o-arrow-up',
            default => null,
        };
    }
}

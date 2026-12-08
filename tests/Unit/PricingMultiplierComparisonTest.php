<?php

namespace Tests\Unit;

use App\Filament\Support\PricingMultiplierComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PricingMultiplierComparisonTest extends TestCase
{
    #[DataProvider('comparisons')]
    public function test_multiplier_direction_color_and_icon(mixed $actual, mixed $parameter, ?string $direction): void
    {
        $this->assertSame($direction, PricingMultiplierComparison::direction($actual, $parameter));
        $this->assertSame(match ($direction) {
            'down' => 'danger', 'up' => 'success', default => null,
        }, PricingMultiplierComparison::color($actual, $parameter));
        $this->assertSame(match ($direction) {
            'down' => 'heroicon-o-arrow-down', 'up' => 'heroicon-o-arrow-up', default => null,
        }, PricingMultiplierComparison::icon($actual, $parameter));
    }

    public static function comparisons(): array
    {
        return [
            'below parameter' => ['4.69', '4.7', 'down'],
            'above parameter' => ['4.71', '4.7', 'up'],
            'equal' => ['4.700000', '4.7', null],
            'division artefact' => ['1.09999999999999', '1.100000', null],
            'six decimal decrease' => ['1.099999', '1.1', 'down'],
            'six decimal increase' => ['1.100001', '1.1', 'up'],
            'zero actual' => [0, 4.7, 'down'],
            'missing actual' => [null, 4.7, null],
            'missing parameter' => [4.7, null, null],
            'zero parameter' => [4.7, 0, null],
            'negative parameter' => [4.7, -1, null],
            'not numeric' => ['n/a', 4.7, null],
            'infinite actual' => [INF, 4.7, null],
            'infinite parameter' => [4.7, INF, null],
        ];
    }
}

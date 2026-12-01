<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminResourceTable;
use App\Models\AdminUiPreference;
use App\Services\Pricing\ForeignRetailCalculator;
use Livewire\Attributes\Locked;

class PricingForeignRetailPriceDistribution extends PricingHufRetailPriceDistribution
{
    protected static ?string $navigationLabel = 'Devizás kisker áreloszlás';

    protected static ?string $title = 'Devizás kisker áreloszlás főcsoportonként';

    protected static ?int $navigationSort = 38;

    #[Locked]
    public string $retailCurrency = 'EUR';

    public static function canAccess(): bool
    {
        return PricingForeignRetailCalculations::canAccess();
    }

    public function mount(): void
    {
        parent::mount();
        $saved = AdminUiPreference::where('user_id', auth()->id())
            ->where('preference_key', 'pricing_foreign_retail_currency')->first()?->value;
        $code = request()->query('currency', $saved['code'] ?? 'EUR');
        abort_unless(is_string($code) && in_array($code, ForeignRetailCalculator::CURRENCIES, true), 422);
        if ($this->retailCurrency !== $code) {
            $this->retailCurrency = $code;
            // Opening a remembered currency is not a user-initiated context change.
            AdminResourceTable::refreshPreservingState($this);
        }
    }

    public function retailCurrencyCode(): string
    {
        return $this->retailCurrency;
    }

    public function retailCurrencyOptions(): array
    {
        return ForeignRetailCalculator::CURRENCIES;
    }

    public function selectRetailCurrency(string $code): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($code, ForeignRetailCalculator::CURRENCIES, true), 422);
        $this->clearPricingContextInteractions();
        $this->retailCurrency = $code;
        AdminUiPreference::updateOrCreate(['user_id' => auth()->id(), 'preference_key' => 'pricing_foreign_retail_currency'], ['value' => ['code' => $code]]);
        $this->refreshPricingContextTable();
    }
}

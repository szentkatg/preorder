<?php

namespace App\Services\Pricing;

use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OutletPriceReviewService extends RetailPriceReviewService
{
    /** Reset only existing outlet rows in the selected project/currency; never approve or recalculate. */
    public function resetProjectToCalculated(PricingProject $project, string $currency): array
    {
        Gate::authorize('update', new PricingCalculationRow);
        Gate::authorize('update', $project);

        return DB::transaction(function () use ($project, $currency): array {
            $project = PricingProject::lockForUpdate()->findOrFail($project->id);
            if (! $project->isOpenForPricing()) {
                throw new DomainException('Lezárt árprojekt outlet árai nem állíthatók vissza.');
            }
            $lists = app(OutletCalculationService::class)->lists($project, $currency);
            if ($lists->isEmpty()) {
                throw new DomainException('Nincs konfigurált outlet árlista az aktuális pénznemhez.');
            }
            $rows = PricingCalculationRow::where('pricing_project_id', $project->id)->where('price_type', PricingCalculationRow::TYPE_OUTLET)
                ->whereIn('price_list_id', $lists->modelKeys())->whereHas('currency', fn ($query) => $query->where('code', $currency))
                ->whereHas('product', fn ($query) => $query->forPricingProject($project->id)->where('active', true)->where('season_id', $project->season_id))
                ->orderBy('id')->lockForUpdate()->get();
            $result = ['reset' => 0, 'unchanged' => 0, 'skipped' => 0, 'reasons' => []];
            foreach ($rows as $row) {
                try {
                    Gate::authorize('update', $row);
                    if ($row->calculated_price === null || (float) $row->calculated_price <= 0) {
                        throw new DomainException('Hiányzó kalkulált outletár; előbb újraszámítás szükséges.');
                    }
                    if ($row->manual_price === null && $row->retained_price === null && ! $row->requires_review
                        && $row->status === PricingCalculationRow::STATUS_CALCULATED
                        && $row->approved_by === null && $row->reviewed_by === null && $row->approved_at === null && $row->reviewed_at === null
                        && ! isset($row->calculation_snapshot['approval'])) {
                        $this->assertEditableCalculation($row);
                        $result['unchanged']++;

                        continue;
                    }
                    // This clears both overrides and approval without accepting/approving the price.
                    $this->setManualPrice($row, null);
                    $result['reset']++;
                } catch (DomainException|AuthorizationException|ModelNotFoundException $exception) {
                    $reason = match (true) {
                        $exception instanceof AuthorizationException => 'Nincs módosítási jogosultság.',
                        $exception instanceof ModelNotFoundException => 'Az ársor vagy forrása már nem létezik.',
                        default => $exception->getMessage(),
                    };
                    $result['skipped']++;
                    $result['reasons'][$reason] = ($result['reasons'][$reason] ?? 0) + 1;
                }
            }

            return $result;
        });
    }

    protected function assertEditableCalculation(PricingCalculationRow $stored): void
    {
        if ($stored->price_type !== 'outlet' || ! ($stored->pricingProject?->isOpenForPricing() ?? false)) {
            throw new DomainException('Csak nyitott árprojekt outlet ára módosítható.');
        }
        app(OutletCalculator::class)->assertCurrent($stored);
    }

    public function approveCurrentPrice(PricingCalculationRow $row, string $status = PricingCalculationRow::STATUS_APPROVED): PricingCalculationRow
    {
        return $this->approveWithMinimumCheck($row, false, $status);
    }

    public function acceptCalculatedPrice(PricingCalculationRow $row): PricingCalculationRow
    {
        return $this->approveWithMinimumCheck($row, true);
    }

    private function approveWithMinimumCheck(PricingCalculationRow $row, bool $reset, string $status = PricingCalculationRow::STATUS_APPROVED): PricingCalculationRow
    {
        Gate::authorize('update', $row);

        return DB::transaction(function () use ($row, $reset, $status): PricingCalculationRow {
            PricingProject::whereKey($row->pricing_project_id)->lockForUpdate()->firstOrFail();
            $stored = PricingCalculationRow::lockForUpdate()->findOrFail($row->id);
            Gate::authorize('update', $stored);
            $this->assertEditableCalculation($stored);
            if (! $stored->outletDiscountIsSufficient($reset ? $stored->calculated_price : $stored->final_price)) {
                throw new DomainException('Az outlet tényleges kedvezménye kisebb az előírt minimumnál. Csökkentsd az outlet árat vagy módosítsd a kerekítést.');
            }

            return $reset ? parent::acceptCalculatedPrice($stored) : parent::approveCurrentPrice($stored, $status);
        });
    }
}

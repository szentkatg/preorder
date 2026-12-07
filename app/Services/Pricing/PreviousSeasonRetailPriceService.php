<?php

namespace App\Services\Pricing;

use App\Models\PricingCalculationRow;
use App\Models\PricingProject;
use App\Models\Product;
use App\Models\Season;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PreviousSeasonRetailPriceService
{
    public function previousSeason(?Season $season): ?Season
    {
        if (! preg_match('/^([WS])(\d{2})$/i', trim($season?->code ?? ''), $matches) || (int) $matches[2] === 0) {
            return null;
        }
        $code = strtoupper($matches[1]).str_pad((string) ((int) $matches[2] - 1), 2, '0', STR_PAD_LEFT);

        return Season::query()->whereRaw('UPPER(code) = ?', [$code])->first();
    }

    public function setPair(PricingProject $project, Product $product, string $mode, ?int $previousProductId): void
    {
        Gate::authorize('update', $product);
        Gate::authorize('update', new PricingCalculationRow);
        DB::transaction(function () use ($project, $product, $mode, $previousProductId): void {
            $project = PricingProject::query()->lockForUpdate()->findOrFail($project->id);
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            Gate::authorize('update', $product);
            if (! $project->isOpenForPricing() || $product->season_id != $project->season_id
                || ! in_array($mode, ['auto', 'manual', 'none'], true)) {
                throw new DomainException('Csak az aktuális, nem lezárt árprojekt terméke párosítható.');
            }
            $previous = $this->previousSeason($project->season);
            if ($mode === 'manual' && (! $previous || ! Product::query()->where('season_id', $previous->id)->whereKey($previousProductId)->exists())) {
                throw new DomainException('Az előző azonos típusú szezonból válassz terméket.');
            }
            $product->previous_season_match_override = $mode !== 'auto';
            $product->previous_season_product_id = $mode === 'manual' ? $previousProductId : null;
            $product->save();
        });
    }

    public function pairQuery(?int $seasonId): QueryBuilder
    {
        [$season, $previous] = $this->seasonContext($seasonId);

        return $this->pairQueryFor($season, $previous);
    }

    /** Resolve all selected seasons in a fixed number of queries, once per page request. */
    public function seasonContexts(array $seasonIds): array
    {
        if ($seasonIds === []) {
            return [];
        }
        $current = Season::whereIn('id', array_unique($seasonIds))->get();
        $codes = [];
        foreach ($current as $season) {
            if (preg_match('/^([WS])(\d{2})$/i', trim($season->code), $matches)) {
                foreach ([1, 2] as $offset) {
                    if ((int) $matches[2] >= $offset) {
                        $codes[] = strtoupper($matches[1]).str_pad((string) ((int) $matches[2] - $offset), 2, '0', STR_PAD_LEFT);
                    }
                }
            }
        }
        $history = $codes === [] ? collect() : Season::whereIn(DB::raw('UPPER(code)'), array_unique($codes))->get()->keyBy(fn ($season) => strtoupper($season->code));
        $contexts = [];
        foreach ($current as $season) {
            $previous = $older = null;
            if (preg_match('/^([WS])(\d{2})$/i', trim($season->code), $matches)) {
                $code = strtoupper($matches[1]);
                $previous = $history->get($code.str_pad((string) ((int) $matches[2] - 1), 2, '0', STR_PAD_LEFT));
                $older = $history->get($code.str_pad((string) ((int) $matches[2] - 2), 2, '0', STR_PAD_LEFT));
            }
            $contexts[$season->id] = [$season, $previous, $older];
        }

        return $contexts;
    }

    public function pairQueryForContext(array $context): QueryBuilder
    {
        return $this->pairQueryFor($context[0], $context[1]);
    }

    public function priceQueryForContexts(array $contexts, int $priceListId): QueryBuilder
    {
        $queries = [];
        foreach ($contexts as $seasonId => [$season, $previous, $older]) {
            $queries[$seasonId] = $this->historicalPriceQuery($season, $previous, $older, priceListId: $priceListId);
        }

        return PricingSeasonQuery::combine($queries);
    }

    /** Resolve at most two same-type historical seasons, in two constant-size queries. */
    private function seasonContext(?int $seasonId): array
    {
        $season = $seasonId ? Season::find($seasonId) : null;
        if (! preg_match('/^([WS])(\d{2})$/i', trim($season?->code ?? ''), $matches)) {
            return [$season, null, null];
        }
        $codes = [];
        foreach ([1, 2] as $offset) {
            if ((int) $matches[2] >= $offset) {
                $codes[$offset] = strtoupper($matches[1]).str_pad((string) ((int) $matches[2] - $offset), 2, '0', STR_PAD_LEFT);
            }
        }
        $seasons = Season::query()->whereIn(DB::raw('UPPER(code)'), array_values($codes))->get()
            ->keyBy(fn (Season $item): string => strtoupper($item->code));

        return [$season, $seasons->get($codes[1] ?? ''), $seasons->get($codes[2] ?? '')];
    }

    private function currentProduct(): QueryBuilder
    {
        return DB::table('products as current_product')->whereColumn('current_product.id', 'pricing_calculation_rows.product_id');
    }

    private function pairQueryFor(?Season $season, ?Season $previous): QueryBuilder
    {
        $current = $this->currentProduct();
        if (! $season || ! $previous) {
            return $current->selectRaw('NULL');
        }
        $automatic = $this->automaticCandidates($season, $previous)->select('prior_match.product_id')->where('prior_match.candidate_count', 1);
        $manual = DB::table('products as manual_product')->select('manual_product.id')
            ->whereColumn('manual_product.id', 'current_product.previous_season_product_id')
            ->where('manual_product.season_id', $previous->id);

        return $current->selectRaw('CASE WHEN current_product.previous_season_match_override = 1 THEN ('.$manual->toSql().') ELSE ('.$automatic->toSql().') END',
            [...$manual->getBindings(), ...$automatic->getBindings()]);
    }

    private function automaticCandidates(Season $season, Season $previous): QueryBuilder
    {
        [$priorName, $priorBindings] = $this->normalizedName('prior_product', $previous);
        [$currentName, $currentBindings] = $this->normalizedName('current_product', $season);
        // Materialize the historical names by brand once, not a full normalized
        // product scan for every current row. A group must be unambiguous.
        $groups = DB::table('products as prior_product')->where('prior_product.season_id', $previous->id)
            ->selectRaw('prior_product.brand_id, MIN(prior_product.id) AS product_id, COUNT(*) AS candidate_count, UPPER('.$priorName.') AS match_name', $priorBindings)
            ->groupBy('prior_product.brand_id', 'match_name')->havingRaw("match_name <> ''");

        return DB::query()->fromSub($groups, 'prior_match')
            ->whereRaw('(prior_match.brand_id = current_product.brand_id OR (prior_match.brand_id IS NULL AND current_product.brand_id IS NULL))')
            ->whereRaw('prior_match.match_name = UPPER('.$currentName.')', $currentBindings);
    }

    private function normalizedName(string $alias, Season $season): array
    {
        // MySQL LENGTH counts UTF-8 bytes, not characters; SQLite LENGTH counts characters.
        $length = DB::connection()->getDriverName() === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';
        $name = "TRIM({$alias}.name_hu)";
        $code = strtoupper(trim($season->code));
        $year = substr($code, -2);
        $sql = "CASE WHEN UPPER(SUBSTR({$name}, -3)) = ? THEN TRIM(SUBSTR({$name}, 1, {$length}({$name}) - 3))
            WHEN SUBSTR({$name}, -2) = ? THEN TRIM(SUBSTR({$name}, 1, {$length}({$name}) - 2)) ELSE {$name} END";

        return [$sql, [$code, $year]];
    }

    public function matchCountQuery(?int $seasonId): QueryBuilder
    {
        [$season, $previous] = $this->seasonContext($seasonId);

        return $this->matchCountQueryFor($season, $previous);
    }

    private function matchCountQueryFor(?Season $season, ?Season $previous): QueryBuilder
    {
        $query = $this->currentProduct();
        if (! $season || ! $previous) {
            return $query->selectRaw('0');
        }
        $count = $this->automaticCandidates($season, $previous)->select('prior_match.candidate_count');

        return $query->selectRaw('COALESCE(('.$count->toSql().'), 0)', $count->getBindings());
    }

    public function priceQuery(?int $seasonId): QueryBuilder
    {
        return $this->historicalPriceQuery(...$this->seasonContext($seasonId));
    }

    private function historicalPriceQuery(?Season $season, ?Season $previous, ?Season $older, bool $sourceCode = false, ?int $priceListId = null): QueryBuilder
    {
        $primary = $this->priceForPair($this->pairQueryFor($season, $previous), $previous, $sourceCode, $priceListId);
        if (! $season || ! $older) {
            return $primary;
        }
        $olderCandidates = $this->automaticCandidates($season, $older)->select('prior_match.product_id')->where('prior_match.candidate_count', 1);
        $olderPair = $this->currentProduct()->where('current_product.previous_season_match_override', false)
            ->selectSub($olderCandidates, 'older_product_id');
        if ($previous) {
            // Ambiguity is a data issue, not permission to silently use an older
            // season. Explicit manual/none choices likewise never fall back.
            $primaryCount = $this->automaticCandidates($season, $previous)->select('prior_match.candidate_count');
            $olderPair->whereRaw('COALESCE(('.$primaryCount->toSql().'), 0) <= 1', $primaryCount->getBindings());
        }
        $fallback = $this->priceForPair($olderPair, $older, $sourceCode, $priceListId);

        return DB::query()->selectRaw('COALESCE(('.$primary->toSql().'), ('.$fallback->toSql().'))',
            [...$primary->getBindings(), ...$fallback->getBindings()]);
    }

    private function priceForPair(QueryBuilder $pair, ?Season $previous, bool $sourceCode, ?int $priceListId = null): QueryBuilder
    {
        $query = DB::table('price_list_items as previous_price')->whereNotNull('previous_price.net_price')
            ->where('previous_price.season_id', $previous?->id ?? 0)
            ->where('previous_price.product_id', $pair)->limit(1);
        $priceListId === null
            ? $query->whereColumn('previous_price.price_list_id', 'pricing_calculation_rows.price_list_id')
            : $query->where('previous_price.price_list_id', $priceListId);

        return $sourceCode ? $query->selectRaw('?', [$previous?->code]) : $query->select('previous_price.net_price');
    }

    public function addColumns(Builder $query, ?int $seasonId): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('pricing_calculation_rows.*');
        }

        [$season, $previous, $older] = $this->seasonContext($seasonId);

        return $query->selectSub($this->historicalPriceQuery($season, $previous, $older), 'previous_season_price')
            ->selectSub($this->historicalPriceQuery($season, $previous, $older, sourceCode: true), 'previous_season_price_season_code')
            ->selectSub($this->pairQueryFor($season, $previous), 'matched_previous_product_id')
            ->selectSub($this->matchCountQueryFor($season, $previous), 'previous_season_match_count')
            ->selectSub($this->matchCountQueryFor($season, $older), 'previous_season_fallback_match_count');
    }
}

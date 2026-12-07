<?php

namespace App\Services\Pricing;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PricingSeasonQuery
{
    /** Choose history by the row's project season, not the first selected project. */
    public static function combine(array $queries): Builder
    {
        if ($queries === []) {
            return DB::query()->selectRaw('NULL');
        }
        if (count($queries) === 1) {
            return reset($queries);
        }
        $sql = 'CASE (SELECT history_project.season_id FROM pricing_projects AS history_project WHERE history_project.id = pricing_calculation_rows.pricing_project_id)';
        $bindings = [];
        foreach ($queries as $seasonId => $query) {
            $sql .= ' WHEN ? THEN ('.$query->toSql().')';
            array_push($bindings, $seasonId, ...$query->getBindings());
        }

        return DB::query()->selectRaw($sql.' ELSE NULL END', $bindings);
    }
}

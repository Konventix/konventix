<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Support\Facades\DB;
use Konventix\Resources\Models\Plan;

/**
 * Zone labels per plan, read from the documents of the given plans (display
 * only; availability never comes from the document).
 *
 * The zone elements are picked out in SQL (`jsonb_array_elements`) so that a
 * plan with thousands of places is never hydrated into its data objects just
 * to read a handful of zone labels; the callers hit this on every options
 * request (#482). A label falls back to the zone's ref, then to an empty
 * string, as before.
 */
final class PlanZoneLabels
{
    /**
     * @param  list<string>  $planIds
     * @return array<string, array<string, string>>
     */
    public static function forPlans(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $labels = [];

        $rows = Plan::withoutBrandScope()
            ->whereIn('resource_plans.id', $planIds)
            ->crossJoin(DB::raw("jsonb_array_elements(resource_plans.document->'elements') as element"))
            ->whereRaw("element->>'kind' = 'zone'")
            ->toBase()
            ->selectRaw("resource_plans.id as plan_id, element->>'id' as zone_id, coalesce(element->>'label', element->>'ref', '') as label")
            ->get();

        foreach ($rows as $row) {
            $labels[$row->plan_id][$row->zone_id] = (string) $row->label;
        }

        return $labels;
    }
}

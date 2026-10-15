<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Models\Plan;

/**
 * Zone labels per plan, read from the documents of the given plans (display
 * only; availability never comes from the document).
 */
final class PlanZoneLabels
{
    /**
     * @param  list<string>  $planIds
     * @return array<string, array<string, string>>
     */
    public static function forPlans(array $planIds): array
    {
        $labels = [];

        foreach (Plan::withoutBrandScope()->whereIn('id', $planIds)->get(['id', 'document']) as $plan) {
            foreach ($plan->document->elements as $element) {
                if ($element->kind->value === 'zone') {
                    $labels[$plan->id][$element->id] = (string) ($element->label ?? $element->ref ?? '');
                }
            }
        }

        return $labels;
    }
}

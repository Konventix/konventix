<?php

declare(strict_types=1);

namespace Konventix\Resources\Seating;

use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Seating\SeatCategories;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Models\ResourceType;

/**
 * Resources' binding of Platform's `Seating\SeatCategories` (#803): the
 * event's `unit` categories, which are the ones a person picks a place in
 * (`CreateSeatClaims`); a quantity category (a booth) is booked, not picked.
 *
 * Module-gated per brand at call time, like `ResourcesRowSeating`: a brand
 * without Resources has no categories. Reads with explicit brand and event
 * predicates because the caller may run in the console with no ambient brand
 * (ADR-0010).
 */
final class ResourcesSeatCategories implements SeatCategories
{
    private const string MODULE = 'resources';

    public function forEvent(string $brandId, string $eventId): array
    {
        if (! app(ModuleGate::class)->isActiveForBrand(self::MODULE, $brandId)) {
            return [];
        }

        $categories = [];

        $types = ResourceType::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('mode', CapacityMode::Unit->value)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name']);

        foreach ($types as $type) {
            $categories[(string) $type->id] = $type->name;
        }

        return $categories;
    }
}

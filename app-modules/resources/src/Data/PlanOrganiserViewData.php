<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Everything the organiser's plan view and its beamer page need in one prop
 * (ADR-0009, D-RES-04): the event's published plans, the event's categories,
 * the stations on offer as viewpoints, the saved views of those plans, and
 * the occupancy of the plan the page opens on (`selectedPlanId`) — the other
 * plans' occupancy is fetched when their tab is opened, and every poll after
 * that is the occupancy endpoint's.
 *
 * `canManagePresets` is `manage-plans`: it lets the page offer rename and
 * delete on saved views the viewer did not save. `selectedPlanId` is null
 * (and `plans` empty) for an event with no published plan.
 */
#[TypeScript]
final class PlanOrganiserViewData extends Data
{
    /**
     * @param  list<PlanViewData>  $plans
     * @param  list<CategoryData>  $categories
     * @param  list<StationData>  $stations
     * @param  list<PlanViewPresetData>  $presets
     */
    public function __construct(
        public readonly string $eventId,
        public readonly ?string $eventName,
        #[DataCollectionOf(PlanViewData::class)]
        public readonly array $plans,
        #[DataCollectionOf(CategoryData::class)]
        public readonly array $categories,
        #[DataCollectionOf(StationData::class)]
        public readonly array $stations,
        #[DataCollectionOf(PlanViewPresetData::class)]
        public readonly array $presets,
        public readonly ?string $selectedPlanId,
        public readonly PlanOccupancyData $occupancy,
        public readonly bool $canManagePresets,
    ) {}
}

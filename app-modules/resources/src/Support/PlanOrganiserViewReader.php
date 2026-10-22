<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Support\Collection;
use Konventix\Resources\Data\PlanOccupancyData;
use Konventix\Resources\Data\PlanOrganiserViewData;
use Konventix\Resources\Data\PlanViewData;
use Konventix\Resources\Data\PlanViewEventData;
use Konventix\Resources\Data\PlanViewPresetData;
use Konventix\Resources\Data\StationData;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\Station;

/**
 * The reads that hang off the plans the organiser's plan view already
 * proved (`PlansViewQuery`, `PlanViewPresetsQuery`, `EventStationsQuery`;
 * the R17/R18 pattern of `PlanConsoleReader`): the page's one prop and the
 * chooser's event rows. No capability of its own, and nothing of its own to
 * read beyond the rows it was handed — the occupancy and the categories come
 * from `PlanConsoleReader`, so the plan view and the editor never compute
 * them differently. Runs on the admin host, so every query escapes
 * `BrandScope` (ADR-0029).
 */
final class PlanOrganiserViewReader
{
    public function __construct(private readonly PlanConsoleReader $console) {}

    /**
     * The page's prop. `$plans` are the event's published plans in tab
     * order, `$presets` and `$stations` those of exactly these plans;
     * `$selectedPlanId` (a plan of `$plans`, or null for the first) is the one
     * whose occupancy travels with the page.
     *
     * @param  Collection<int, Plan>  $plans
     * @param  Collection<int, PlanViewPreset>  $presets
     * @param  Collection<int, Station>  $stations
     */
    public function build(
        ResourceEventWindow $window,
        Collection $plans,
        Collection $presets,
        Collection $stations,
        ?string $selectedPlanId,
        ?string $viewerId,
        bool $canManagePresets,
        bool $mayOpenRegistrations,
        bool $mayEditGroupNames = false,
    ): PlanOrganiserViewData {
        $selected = $plans->firstWhere('id', $selectedPlanId) ?? $plans->first();

        return new PlanOrganiserViewData(
            eventId: $window->event_id,
            eventName: $window->name,
            plans: array_values($plans->map(fn (Plan $plan): PlanViewData => PlanViewData::fromModel($plan))->all()),
            categories: $selected === null ? [] : $this->console->categories($selected),
            stations: array_values($stations->map(fn (Station $station): StationData => StationData::ofStation($station))->all()),
            presets: array_values($presets->map(fn (PlanViewPreset $preset): PlanViewPresetData => PlanViewPresetData::ofPreset($preset, $viewerId))->all()),
            selectedPlanId: $selected?->id,
            occupancy: $selected === null ? new PlanOccupancyData(places: []) : $this->console->occupancy($selected, $mayOpenRegistrations, withCompetitionEntries: true, mayEditGroupNames: $mayEditGroupNames),
            canManagePresets: $canManagePresets,
        );
    }

    /**
     * The chooser's rows: the events that have a published plan, with the
     * name Event's contract events projected and the number of plans.
     *
     * @param  Collection<int, Plan>  $plans  published plans, any events of the console's brands
     * @param  array<string, string>  $brandNames  by brand id; shown only when the console spans more than one brand
     * @return list<PlanViewEventData>
     */
    public function events(Collection $plans, array $brandNames): array
    {
        $names = ResourceEventWindow::withoutBrandScope()
            ->whereIn('brand_id', array_keys($brandNames))
            ->whereIn('event_id', $plans->pluck('event_id')->unique()->all())
            ->pluck('name', 'event_id');
        $showBrand = count($brandNames) > 1;

        return array_values($plans
            ->groupBy('event_id')
            ->map(fn (Collection $group, string $eventId): PlanViewEventData => new PlanViewEventData(
                id: $eventId,
                name: (string) ($names[$eventId] ?? $eventId),
                brandName: $showBrand ? ($brandNames[(string) $group->first()->brand_id] ?? null) : null,
                plans: $group->count(),
            ))
            ->sortBy(fn (PlanViewEventData $event): string => mb_strtolower($event->name))
            ->all());
    }
}

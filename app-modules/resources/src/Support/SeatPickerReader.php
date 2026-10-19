<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Data\CategoryData;
use Konventix\Resources\Data\PlanAvailabilityData;
use Konventix\Resources\Data\PlanViewData;
use Konventix\Resources\Data\SeatClaimData;
use Konventix\Resources\Data\SeatPickerData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;

/**
 * What the seat picker reads for a claim somebody has already proven is
 * theirs (`MySeatClaimQuery`, `MyAdmissionSeatQuery`): the event's
 * categories, its published plans, the places the claim holds now and the
 * availability map. It carries no capability of its own — the claim (and the
 * admission) the caller passes is the whole narrowing — and it lives in
 * `Support`, not `Queries`, for that reason (ADR-0015 R17).
 *
 * Every category of the event is sent, not only the claim's: all places
 * render and the ineligible ones say why (design §7.4). Only published plans
 * are sent; availability still names places on unpublished plans as
 * `unavailable` so the map and the plan list cannot disagree. Per ticket
 * (`$admission` given) the page may select one place and starts from the
 * place bound to that ticket; per registration it may select the claim's
 * quantity and starts from every place the claim holds.
 */
final class SeatPickerReader
{
    public function __construct(private readonly ComputePlanAvailability $availability) {}

    /**
     * The newest live claim of the admission's registration. The own-row
     * Query has already proven one exists; a race that released it in
     * between answers 404 like any other missing row.
     */
    public function claimOfAdmission(ResourceAdmission $admission): ResourceClaim
    {
        return ResourceClaim::query()
            ->where('registration_id', $admission->registration_id)
            ->where('state', '!=', ClaimState::Released)
            ->orderByDesc('created_at')
            ->firstOrFail();
    }

    public function availability(ResourceClaim $claim): PlanAvailabilityData
    {
        return $this->availability->handle($claim);
    }

    public function pickerData(ResourceClaim $claim, ?ResourceAdmission $admission = null): SeatPickerData
    {
        $categories = array_values(ResourceType::query()
            ->where('event_id', $claim->event_id)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (ResourceType $type): CategoryData => CategoryData::fromModel($type))
            ->all());

        $plans = array_values(Plan::query()
            ->where('event_id', $claim->event_id)
            ->whereNotNull('published_at')
            ->orderBy('name')
            ->get()
            ->map(fn (Plan $plan): PlanViewData => PlanViewData::fromModel($plan))
            ->all());

        $bookings = ResourceBooking::query()
            ->where('claim_id', $claim->getKey())
            ->whereIn('state', BookingState::occupyingValues());

        if ($admission === null) {
            $bookings->orderBy('created_at');
        } else {
            $bookings->where('admission_id', $admission->id);
        }

        $currentPlaceIds = array_values($bookings->pluck('resource_id')->all());

        // #282, 2026-09-24: the claim's own categories, by name, out of the
        // event's categories already loaded above — no second query.
        $categoryNames = array_values(array_map(
            fn (CategoryData $category): string => $category->name,
            array_filter($categories, fn (CategoryData $category): bool => in_array($category->id, $claim->resource_type_ids, true)),
        ));

        return new SeatPickerData(
            registrationId: $claim->registration_id,
            claim: SeatClaimData::fromModel($claim, ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id), $categoryNames),
            categories: $categories,
            plans: $plans,
            availability: $this->availability->handle($claim),
            currentPlaceIds: $currentPlaceIds,
            admissionId: $admission?->id,
            maxPlaces: $admission === null ? null : 1,
        );
    }
}

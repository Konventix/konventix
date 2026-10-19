<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Resources\Data\AdmissionSeatRowData;
use Konventix\Resources\Data\SeatSummaryData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\MySeatClaimQuery;

/**
 * The seat summary on "Meine Registrierung" (slot `registration.mine.show`,
 * seating design §7.4): the claim's state, its place refs, whether its
 * categories still have a free place, and per ticket the place bound to it.
 *
 * The host page has already authorised the viewer for the registration
 * (ADR-0015 R18); the claim is still found through `MySeatClaimQuery` as the
 * signed-in person, so the slot answers `null` — and renders nothing — for
 * anybody who is not the claim's registrant, and with nobody signed in.
 */
final class BuildSeatSummary
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly HasFreePlaceForClaim $freePlace,
    ) {}

    public function handle(string $registrationId): ?SeatSummaryData
    {
        try {
            $claim = $this->dispatcher->query(MySeatClaimQuery::class, $registrationId)->first();
        } catch (MissingActor) {
            return null;
        }

        if ($claim === null) {
            return null;
        }

        $placeIds = ResourceBooking::query()
            ->where('claim_id', $claim->getKey())
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id');

        $refs = array_values(Resource::query()
            ->whereKey($placeIds)
            ->get(['id', 'ref', 'label'])
            ->map(fn (Resource $place): string => $place->ref ?? $place->label)
            ->sort(SORT_NATURAL)
            ->values()
            ->all());

        $noFreePlaces = ! $this->freePlace->handle($claim);

        // #282, 2026-09-24: the names behind the claim's `resourceTypeIds`,
        // so the explicit "category full" state can name them without the
        // frontend reading another table.
        $categoryNames = array_values(ResourceType::query()
            ->whereKey($claim->resource_type_ids)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('name')
            ->all());

        // Per ticket (#292 §6.4): each admission of the registration and the
        // place bound to it, so the page shows "Ticket 2 — A12" rather than a
        // bag of refs. Numbered in issue order.
        $admissions = ResourceAdmission::query()
            ->where('registration_id', $claim->registration_id)
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->orderBy('created_at')
            ->get();
        $bound = ResourceBooking::query()
            ->where('claim_id', $claim->getKey())
            ->whereNotNull('admission_id')
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id', 'admission_id');
        $boundRefs = Resource::query()
            ->whereKey($bound->values())
            ->get(['id', 'ref', 'label'])
            ->mapWithKeys(fn (Resource $place): array => [$place->id => $place->ref ?? $place->label]);
        $rows = array_values($admissions->values()->map(fn (ResourceAdmission $admission, int $index): AdmissionSeatRowData => new AdmissionSeatRowData(
            admissionId: $admission->id,
            number: $index + 1,
            placeRef: $bound->has($admission->id) ? ($boundRefs->get($bound->get($admission->id)) ?? null) : null,
            isHeld: $admission->holder_user_id !== null,
        ))->all());

        return SeatSummaryData::ofClaim($claim, $refs, $noFreePlaces, $rows, $categoryNames);
    }
}

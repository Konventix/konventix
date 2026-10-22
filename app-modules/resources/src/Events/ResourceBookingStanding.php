<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

/**
 * A confirmed booking, announced again as it stands now (#103): the backfill
 * of `resources:replay-seats`, in the shape of `ResourceBookingConfirmed`.
 *
 * It is its own event, not a replay of the confirmed one, because that event
 * is the moment a seat was placed and its metrics listener counts it: a
 * replay through it would inflate `resource_bookings_total` and the per-ticket
 * counter. Only projections listen to this one, the same split as
 * `RegistrationStandingAnnounced`. Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class ResourceBookingStanding
{
    public function __construct(
        public string $bookingId,
        public string $resourceId,
        public string $brandId,
        public string $holderType,
        public ?string $holderId,
        public ?string $registrationId,
        public int $quantity,
        public string $startsAt,
        public string $endsAt,
        public string $confirmedAt,
        public string $eventId,
        public string $resourceTypeId,
        public ?string $claimId,
        public string $label,
        public ?string $ref,
        public ?string $admissionId = null,
        public ?string $resourceTypeName = null,
        /** The row of the plan the place is in (ADR-0090, #615); null for a place in no row. Additive. */
        public ?string $seatRowId = null,
        /** The row's label ("Reihe 3") at the moment of the event, so a ticket can say it without reading Resources' tables. Additive. */
        public ?string $seatRowLabel = null,
    ) {}
}

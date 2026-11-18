<?php

declare(strict_types=1);

namespace Konventix\Registration\Events;

/**
 * The payer chose to settle later — by bank transfer or at the entrance —
 * and the registration holds its place without being confirmed (ADR-0071
 * point 3). **Resources consumes this** exactly as it consumes
 * `RegistrationConfirmed`: claims are fulfilled and the seat pick opens
 * (ADR-0071 point 4). **Admission deliberately does not** — no admission
 * exists before `OrderPaid` confirms the registration, so the door cannot
 * admit an unpaid person (ADR-0005).
 *
 * `grants` and `registrantUserId` carry what `RegistrationConfirmed` carries
 * for the same purpose, built by the same `BuildsGrantPayload` (quantity
 * already multiplied), so a consumer never reads a Registration table.
 * Emitted once per registration, on the first deferral with approval
 * satisfied, or on approval of a registration already deferred.
 *
 * `dueOn` (trailing, #614, row tickets design §8) is the calendar day
 * (`Y-m-d`) Commerce announced for a bank transfer, null at the entrance and
 * for a payer who has not got one; Registration keeps it beside
 * `settlement_deferred_via` so an announcement made later, on approval, still
 * carries it. It is the day as first announced: a payer who later switches
 * provider changes Registration's record, not this event, which is emitted
 * once.
 *
 * @phpstan-type GrantPayload array{kind: string, role: string, quantity: int, resource_type_id: string|null, resource_type_ids: list<string>|null, seating_mode: string|null, row_seats_min: int|null, row_seats_max: int|null, source?: string}
 */
final class RegistrationAwaitingDeferredSettlement
{
    /**
     * @param  list<GrantPayload>  $grants
     */
    public function __construct(
        public readonly string $registrationId,
        public readonly string $brandId,
        public readonly string $eventId,
        public readonly string $registrationTypeId,
        public readonly string $registrantUserId,
        public readonly string $provider,
        public readonly array $grants,
        public readonly string $awaitingSince,
        public readonly ?string $dueOn = null,
    ) {}
}

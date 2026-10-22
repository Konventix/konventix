<?php

declare(strict_types=1);

namespace Konventix\Platform\Audience;

/**
 * "Holds a valid ticket for this event" as one Platform contract (D-PLT-23,
 * ADR-0085), in `EventAudience`'s shape: tagged contributors, and with none
 * bound the answer is false and null — fail closed. Narrower than
 * `EventAudience` on purpose: a confirmed registration or an accepted shift
 * is not a ticket. What counts is Admission's rule (D-CMP-40): a non-revoked
 * admission in the person's own name, crew admissions included.
 *
 * Asked by Competition before an entry (D-CMP-37) and by Commerce before a
 * pickup order (D-COM-21). `admissionIdFor()` names the admission the
 * caller then locks through `Events\AdmissionLockRequested`.
 *
 * Bound `scoped()` like `EventAudience`, but deliberately **not memoised**:
 * a listener reacting to a revocation in the same request asks again and
 * must see the revoked ticket gone, and the answer is one indexed read.
 */
final class TicketHolding
{
    public const string TAG = 'konventix.ticket-holding';

    /**
     * @param  iterable<TicketHoldingContributor>  $contributors
     */
    public function __construct(private readonly iterable $contributors) {}

    public function holds(string $userId, string $eventId): bool
    {
        return $this->admissionIdFor($userId, $eventId) !== null;
    }

    /**
     * The first contributor's answer, in tag order; null when none answers.
     */
    public function admissionIdFor(string $userId, string $eventId): ?string
    {
        foreach ($this->contributors as $contributor) {
            $admissionId = $contributor->admissionIdFor($userId, $eventId);

            if ($admissionId !== null) {
                return $admissionId;
            }
        }

        return null;
    }
}

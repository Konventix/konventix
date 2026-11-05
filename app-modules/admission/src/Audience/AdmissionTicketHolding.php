<?php

declare(strict_types=1);

namespace Konventix\Admission\Audience;

use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Audience\TicketHoldingContributor;

/**
 * Admission's answer to Platform's `TicketHolding` (D-PLT-23, ADR-0085):
 * what a valid ticket is (D-CMP-40) — an admission of the event **held by
 * this person** (`holder_user_id`; a ticket they only bought does not
 * count), `issued` or `assigned` (revoked and expired do not), crew
 * admissions included. Check-in is irrelevant, as for `EventAudience`.
 *
 * When the person holds several, the choice is deterministic, in this order:
 *
 * 1. **one that is already locked** — a second entry rests on the same
 *    ticket, so the others stay free to hand on;
 * 2. **one from a registration before a crew admission** — a crew ticket
 *    ends with the person's crew membership (`RevokeCrewAdmission`), and a
 *    lock on it would release, and its entry with it, whenever the crew list
 *    or a rota is reshuffled;
 * 3. **the oldest** (`created_at`, then the ULID).
 *
 * `Actions\LockAdmission` re-checks the same rule under a row lock, so an
 * answer that went stale before the lock request is refused, not obeyed.
 * Escapes the brand scope and filters on the ids it is given — the caller
 * may be any host or a listener (`.ai/rules/app-modules-src.md`).
 */
final class AdmissionTicketHolding implements TicketHoldingContributor
{
    public function admissionIdFor(string $userId, string $eventId): ?string
    {
        $id = Admission::withoutBrandScope()
            ->where('admissions.event_id', $eventId)
            ->where('admissions.holder_user_id', $userId)
            ->whereIn('admissions.state', [AdmissionState::Issued, AdmissionState::Assigned])
            // Postgres orders false before true: `desc` puts locked first,
            // the plain `is not null` puts registration tickets before crew.
            ->orderByRaw('exists (select 1 from admission_locks where admission_locks.admission_id = admissions.id) desc')
            ->orderByRaw('admissions.registration_id is null')
            ->orderBy('admissions.created_at')
            ->orderBy('admissions.id')
            ->value('admissions.id');

        return $id === null ? null : (string) $id;
    }
}

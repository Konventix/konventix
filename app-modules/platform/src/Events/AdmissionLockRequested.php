<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

/**
 * A module asks Admission to lock one admission against holder changes
 * (D-ADM-08, ADR-0085): the origin module's own record — a competition
 * entry, a pickup order — rests on this person holding this ticket, so the
 * ticket must not change hands while the record stands.
 *
 * Declared in Platform rather than in the origin module so that Admission
 * listens to one event whoever asks, and imports no module that asks
 * (ADR-0004). The origin dispatches it **after its own commit**
 * (`Authorization\AfterCommit::dispatch()`); Admission's listener is
 * synchronous, so the lock exists when `event()` returns.
 *
 * - `admissionId` is what `Audience\TicketHolding::admissionIdFor()`
 *   answered for (`holderUserId`, `eventId`). Admission locks it only while
 *   it still belongs to that brand and event, is held by that person and is
 *   neither revoked nor expired; otherwise it answers `AdmissionUnlocked`
 *   with reason `refused` and writes nothing.
 * - `originModule` is the asking module's name (`competition`, `commerce`),
 *   `reason` its own machine key (`competition_entry`), `referenceId` the
 *   ULID of its record. One lock per admission, origin and reference: a
 *   repeat is idempotent and refreshes `reason` and `label`.
 * - `label` is what people read after "Locked by" / "Gesperrt durch", worded
 *   by the origin in the current locale as a neutral noun phrase ("die
 *   Anmeldung zu „CS2 5on5“"). Stored as given (at most 160 characters);
 *   Admission never interprets it.
 *
 * Scalars only (ADR-0004).
 */
final readonly class AdmissionLockRequested
{
    public function __construct(
        public string $admissionId,
        public string $brandId,
        public string $eventId,
        public string $holderUserId,
        public string $originModule,
        public string $reason,
        public string $referenceId,
        public string $label,
    ) {}
}

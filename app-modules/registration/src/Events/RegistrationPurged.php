<?php

declare(strict_types=1);

namespace Konventix\Registration\Events;

/**
 * An abandoned checkout's registration was deleted for good (D-CHK-06).
 * Emitted by `Konventix\Registration\Actions\PurgeAbandonedRegistrations`
 * once per registration, after its row is gone, 30 days after a cart hold
 * ended it before anybody paid, confirmed or invoiced it.
 *
 * It is the cue for every read model keyed on `registration_id` to drop its
 * rows for that registration: Admission, Commerce, Competition, Community and
 * Resources each listen in their own provider (ADR-0004). It is not a
 * business fact about a person — nobody registered, nothing was cancelled by
 * anyone — so no mail, audit-trail or metric consumer should read it as one.
 *
 * Payload is scalars/ULIDs only (ADR-0004) — never an Eloquent model.
 */
final readonly class RegistrationPurged
{
    public function __construct(
        public string $registrationId,
        public string $brandId,
        public string $eventId,
        public string $purgedAt,
    ) {}
}

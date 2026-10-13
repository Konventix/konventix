<?php

declare(strict_types=1);

namespace Konventix\Registration\Events;

/**
 * A registration form was accepted and persisted (SPEC.md "Public contract"
 * table). Emitted by `Konventix\Registration\Actions\SubmitRegistration`.
 *
 * Payload is scalars/ULIDs only (ADR-0004) — never an Eloquent model.
 *
 * `imported` is true when the act came from a history import (`ImportContext`
 * active at emission): a queued listener has no `ImportContext` of its own,
 * so it re-enters one with this flag. Trailing and additive (ADR-0004).
 */
final class RegistrationSubmitted
{
    public function __construct(
        public readonly string $registrationId,
        public readonly string $registrationTypeId,
        public readonly string $eventId,
        public readonly string $brandId,
        public readonly string $registrantUserId,
        public readonly string $settlement,
        public readonly string $confirmationGate,
        public readonly string $submittedAt,
        public readonly bool $imported = false,
    ) {}
}

<?php

declare(strict_types=1);

namespace Konventix\Registration\Events;

/**
 * The type's `confirmation_gate` has been passed — the one event that
 * materializes entitlements (SPEC.md "Public contract" table). Emitted by
 * `Konventix\Registration\Actions\ConfirmRegistration`.
 *
 * `grants` is the scalar projection of `RegistrationType::$grants`
 * (`GrantData::toEventPayload()`): `Konventix\Admission`'s listener issues
 * one `Admission` per unit of `quantity` on every `kind: admission` entry,
 * Resources books `kind: resource_claim` entries first-fit and turns
 * `kind: seating` entries into seat claims — each using only this payload
 * (ADR-0004), never a `RegistrationType` model.
 *
 * `registrantUserId` is here for the seat claim: Resources authorises the
 * picker against it without ever reading a `Registration` row (seating
 * design §7.1).
 *
 * Per ADR-0026, a `settlement: free` registration never causes
 * `RegistrationSettlementRequested` to be emitted alongside this event.
 *
 * `entryConditionKeys` rides **beside** `grants`, never inside one
 * (ADR-0066 §6.4, D-ADM-06): a condition is a property of the act, not of
 * one entitlement it produced. Admission stamps the list on every admission
 * it issues for this registration and hands the `document_at_door` ones to
 * the door; it treats every field as an opaque scalar and reads no
 * Registration table to do it. Empty for every type that declares none,
 * which is every type that existed before this feature.
 *
 * `registrationTypeName` is the type's name at the moment of confirmation,
 * so Admission can label a ticket in the attendee list without reading a
 * `RegistrationType` (attendee-list design §3, #329). Trailing and optional
 * (ADR-0004, additive): every dispatcher written before it still compiles,
 * and a consumer that reads it treats null as "not carried".
 *
 * `imported` is true when the act came from a history import (`ImportContext`
 * active at emission): a queued listener has no `ImportContext` of its own,
 * so it re-enters one with this flag. Trailing and additive (ADR-0004).
 *
 * @phpstan-type GrantPayload array{kind: string, role: string, quantity: int, resource_type_id: string|null, resource_type_ids: list<string>|null, seating_mode: string|null, row_seats_min: int|null, row_seats_max: int|null, source?: string}
 * @phpstan-type EntryConditionPayload array{key: string, label: string, verification: string, document_hint: string|null}
 */
final class RegistrationConfirmed
{
    /**
     * @param  list<GrantPayload>  $grants
     * @param  list<EntryConditionPayload>  $entryConditionKeys
     */
    public function __construct(
        public readonly string $registrationId,
        public readonly string $registrationTypeId,
        public readonly string $eventId,
        public readonly string $brandId,
        public readonly string $registrantUserId,
        public readonly string $confirmedAt,
        public readonly array $grants,
        public readonly array $entryConditionKeys = [],
        public readonly ?string $registrationTypeName = null,
        public readonly bool $imported = false,
    ) {}
}

<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Support\NextAdmissionSerial;
use Konventix\Admission\Support\OwedDoorChecks;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Issues one `Admission` per granted admission entry on a confirmed
 * registration — `{kind: 'admission'} × quantity` — using nothing but scalar
 * arguments (SPEC.md "Consumes" — `RegistrationConfirmed`, TODO.md "Listen to
 * RegistrationConfirmed and issue one admission per granted admission").
 *
 * Deliberately takes primitives, not the Registration event object: the
 * thin `IssueAdmissionsOnRegistrationConfirmed` listener unpacks the event
 * and calls this, so this class — and everything it touches — never needs to
 * know the event class exists. That is what makes "uses only the event
 * payload" a structural property instead of a convention.
 *
 * Idempotent and replayable (TODO.md), keyed on the *issuing occasion*
 * rather than the registration: `$amendmentId` is null for the original
 * confirmation and the amendment's ULID for each delta (ADR-0036). A plain
 * "does this registration have any admissions?" guard was sufficient while a
 * registration received grants exactly once, but it silently swallows every
 * amendment — so the guard is now per occasion, and each admission records
 * which one issued it. `withoutBrandScope()` is the named escape hatch
 * (ADR-0010): the check must hold regardless of which brand is ambient when
 * a replay happens, so it is scoped explicitly from the payload's own
 * `brandId` instead.
 *
 * `'admission'` is written as a literal rather than importing
 * `Konventix\Registration\Enums\GrantKind`: this module does not import
 * Registration at all (see
 * `tests/RegistrationCommerceImportBoundaryTest.php`), so the string is the
 * contract, not the enum.
 *
 * `$registrantUserId` is stored as `buyer_user_id` on every admission this
 * occasion issues (design doc §13, 2026-09-11 amendment "a
 * registration-derived admission is anonymous today"). It is a different
 * fact from `holder_user_id`, which stays null here and is filled later
 * through the existing admission claim links — a group or B2B booking buys
 * admissions for other people, so the buyer and the eventual holder are
 * never the same column.
 *
 * ADR-0015 step 2 (R7): reached only from inside another Action (`->handle()`) or
 * dispatched by a listener or command as its named system actor; nobody may
 * run it as an operation of their own (`SystemOnly`).
 */
final class IssueAdmissionsForRegistration implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    private const string ADMISSION_GRANT_KIND = 'admission';

    public function __construct(private readonly NextAdmissionSerial $serials) {}

    /**
     * @param  list<array{kind: string, role: string, quantity: int, resource_type_id: string|null}>  $grants
     * @param  list<array{key: string, label: string, verification: string, document_hint: string|null}>  $entryConditions
     * @return list<Admission>
     */
    public function handle(
        string $registrationId,
        string $eventId,
        string $brandId,
        string $registrantUserId,
        array $grants,
        ?string $amendmentId = null,
        array $entryConditions = [],
    ): array {
        $alreadyIssued = Admission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $registrationId)
            ->where('amendment_id', $amendmentId)
            ->exists();

        if ($alreadyIssued) {
            return [];
        }

        return DB::transaction(function () use ($registrationId, $eventId, $brandId, $registrantUserId, $grants, $amendmentId, $entryConditions): array {
            $issued = [];

            foreach ($grants as $grant) {
                if ($grant['kind'] !== self::ADMISSION_GRANT_KIND) {
                    continue;
                }

                $quantity = $grant['quantity'];

                for ($unit = 0; $unit < $quantity; $unit++) {
                    $issued[] = $this->issueOne($brandId, $registrationId, $eventId, $registrantUserId, $grant['role'], $amendmentId, $entryConditions);
                }
            }

            return $issued;
        });
    }

    /**
     * @param  list<array{key: string, label: string, verification: string, document_hint: string|null}>  $entryConditions
     */
    private function issueOne(
        string $brandId,
        string $registrationId,
        string $eventId,
        string $registrantUserId,
        string $role,
        ?string $amendmentId,
        array $entryConditions = [],
    ): Admission {
        // brand_id comes from the event payload rather than the resolved
        // context, so a replay outside any brand context issues into the
        // right brand. It is deliberately not fillable — forceFill states the
        // exception explicitly instead of widening mass assignment.
        $admission = new Admission([
            'registration_id' => $registrationId,
            'amendment_id' => $amendmentId,
            'event_id' => $eventId,
            'holder_user_id' => null,
            'buyer_user_id' => $registrantUserId,
            'role' => $role,
            // ADR-0066 D-ADM-06: stamped as handed over, never interpreted
            // and never looked up again. Null rather than an empty array
            // where the confirmation named none, so "this admission predates
            // the feature" and "this type asks for nothing" read alike at
            // the door: nothing to check.
            'entry_conditions' => $entryConditions === [] ? null : $entryConditions,
            'valid_from' => null,
            'valid_until' => null,
            'state' => AdmissionState::Issued,
        ]);

        // The collector number (#824), drawn inside the issuing transaction so
        // the counter's row lock is held until this ticket is committed.
        $admission->forceFill(['brand_id' => $brandId, 'serial' => $this->serials->forEvent($eventId, $brandId)])->save();

        $this->announceDoorChecks($admission, $entryConditions);

        event(new AdmissionIssued(
            admissionId: $admission->id,
            registrationId: $admission->registration_id,
            eventId: $admission->event_id,
            brandId: $admission->brand_id,
            role: $admission->role,
            holderUserId: null,
            issuedAt: $admission->created_at->toIso8601String(),
            buyerUserId: $admission->buyer_user_id,
            ticketReference: TicketReference::of($admission->id),
        ));

        return $admission;
    }

    /**
     * Tells the door what this admission will have to show, through the same
     * PII-free delta feed it already walks (ADR-0033, spec §11).
     *
     * Only `document_at_door` conditions: those are the ones somebody at an
     * entrance can decide. An `operator_checked` condition fills a worklist
     * in the console and has no business travelling to a scanner, and a
     * `self_declared` one was answered by the tick on the form.
     *
     * A condition label beside an opaque admission ULID is the minimum the
     * feature needs to work and carries no name, no address and no id of a
     * person — the feed stays what ADR-0033 made it. The entry is written
     * once, at issuance, so a device that has walked the feed already knows
     * before the queue arrives; it is not part of the revocation stream and
     * does not overwrite one (the client keeps it in its own store).
     *
     * @param  list<array{key: string, label: string, verification: string, document_hint: string|null}>  $entryConditions
     */
    private function announceDoorChecks(Admission $admission, array $entryConditions): void
    {
        $atDoor = array_values(array_filter(
            $entryConditions,
            static fn (array $condition): bool => $condition['verification'] === OwedDoorChecks::VERIFICATION_DOCUMENT_AT_DOOR,
        ));

        if ($atDoor === []) {
            return;
        }

        $entry = new EntranceDeltaEntry([
            'event_id' => $admission->event_id,
            'admission_id' => $admission->id,
            'kind' => EntranceDeltaEntry::KIND_ENTRY_CONDITIONS,
            'payload' => ['conditions' => array_map(static fn (array $condition): array => [
                'key' => $condition['key'],
                'label' => $condition['label'],
                'document_hint' => $condition['document_hint'],
            ], $atDoor)],
        ]);

        $entry->forceFill(['brand_id' => $admission->brand_id])->save();
    }
}

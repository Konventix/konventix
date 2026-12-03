<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Carbon\CarbonImmutable;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\SeatWording;
use Konventix\Admission\Support\TicketReference;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the attendee list (attendee-list design §4.1, D-ATT-01): one
 * **ticket**, so a person with two tickets is two rows and an unassigned
 * ticket is a row with its buyer. Read only from Admission's own tables and
 * read models (D-ATT-07, ADR-0004).
 *
 * - `email` is the holder's, else the buyer's.
 * - `ticketType` is the registration type as `RegistrationSummary` knows it,
 *   else the admission's own `role` (a crew badge has no registration).
 * - `registrationStatus` is the summary's status as projected — `confirmed`,
 *   `cancelled`, `unconfirmed` for an old-shape backfill, or one of
 *   Registration's own states — and null without a summary; the page labels
 *   it.
 * - `seat` is the ticket's own place, else the places its registration holds
 *   without a ticket binding (#103), and `seatCategory` that place's
 *   category name; both null for a ticket nobody seated.
 * - `checkIn` is the latest accepted check-in on the current event day
 *   (`Support\LatestAcceptedCheckIn`), or the latest across every day,
 *   marked `lastKnown`, when no day of the calendar covers now.
 * - `owedDoorChecks` is filled only for a row that can check in now; it
 *   carries the labels the check-in dialog asks about, never an entry
 *   condition's assertion (ADR-0066, Consequences).
 */
#[TypeScript]
final class AttendeeRowData extends Data
{
    /**
     * @param  list<DoorCheckData>  $owedDoorChecks
     */
    public function __construct(
        public readonly string $admissionId,
        public readonly string $reference,
        public readonly string $state,
        public readonly ?string $holderUserId,
        public readonly ?string $holderName,
        public readonly ?string $holderUsername,
        public readonly ?string $buyerUserId,
        public readonly ?string $buyerName,
        public readonly ?string $email,
        public readonly string $ticketType,
        public readonly ?string $seat,
        public readonly ?string $seatCategory,
        public readonly ?string $registrationId,
        public readonly ?string $registrationShortId,
        public readonly ?string $registrationStatus,
        public readonly AttendeeCheckInStateData $checkIn,
        public readonly bool $canCheckIn,
        public readonly bool $canCheckOut,
        #[DataCollectionOf(DoorCheckData::class)]
        public readonly array $owedDoorChecks,
        /** The ticket's running number among the event's tickets (#824); null for a ticket issued before numbering. */
        public readonly ?int $serial = null,
    ) {}

    /**
     * Whether the console offers a check-in: a live ticket that is not in on
     * the current day. Everything else — the day, validity, re-entry — is
     * the core's to decide when the check-in is posted.
     */
    public static function admits(AdmissionState $state, ?string $lastDirection): bool
    {
        return in_array($state, [AdmissionState::Issued, AdmissionState::Assigned], true)
            && $lastDirection !== 'in';
    }

    /**
     * The console's actions on one ticket, stated once for the attendee list
     * and the ticket page so the two cannot drift (Task 5 review M1):
     *
     * - `canCheckIn` is `admits()`;
     * - `canCheckOut` is "in on the current day";
     * - `owedDoorChecks` is what `OwedDoorChecks` found, but only for a
     *   ticket that can check in, and never outside every event day — the
     *   core refuses any check-in then (`outside_event_day`), so the dialog
     *   asks nothing and shows the core's sentence.
     *
     * @param  list<array{key: string, label: string, documentHint: string|null, source?: 'type'|'event'}>  $owed
     * @return array{canCheckIn: bool, canCheckOut: bool, owedDoorChecks: list<DoorCheckData>}
     */
    public static function actions(AdmissionState $state, ?string $lastDirection, bool $outsideEveryDay, array $owed): array
    {
        $canCheckIn = self::admits($state, $lastDirection);

        return [
            'canCheckIn' => $canCheckIn,
            'canCheckOut' => $lastDirection === 'in',
            'owedDoorChecks' => $canCheckIn && ! $outsideEveryDay
                ? array_map(
                    static fn (array $check): DoorCheckData => new DoorCheckData($check['key'], $check['label'], $check['documentHint'], $check['source'] ?? 'type'),
                    $owed,
                )
                : [],
        ];
    }

    /**
     * A row of `Queries\AttendeeListQuery`, whose joins put the people, the
     * summary and the latest check-in on the model as extra attributes.
     * `$lastKnown` is `CheckInDay::$outsideEveryDay`.
     *
     * @param  list<array{key: string, label: string, documentHint: string|null, source?: 'type'|'event'}>  $owedDoorChecks
     */
    public static function ofListRow(Admission $admission, array $owedDoorChecks, bool $lastKnown = false): self
    {
        $direction = self::nullableString($admission->getAttribute('last_direction'));
        $scannedAt = self::nullableString($admission->getAttribute('last_scanned_at'));
        $holderId = $admission->holder_user_id;
        $registrationId = $admission->registration_id;
        $actions = self::actions($admission->state, $direction, $lastKnown, $owedDoorChecks);

        return new self(
            admissionId: $admission->id,
            reference: TicketReference::of($admission->id),
            state: $admission->state->value,
            holderUserId: $holderId,
            holderName: self::nullableString($admission->getAttribute('holder_name')),
            holderUsername: self::nullableString($admission->getAttribute('holder_username')),
            buyerUserId: $admission->buyer_user_id,
            buyerName: self::nullableString($admission->getAttribute('buyer_name')),
            email: self::nullableString($admission->getAttribute('holder_email'))
                ?? self::nullableString($admission->getAttribute('buyer_email')),
            ticketType: self::nullableString($admission->getAttribute('type_name')) ?? $admission->role,
            seat: self::seatWords($admission),
            seatCategory: self::nullableString($admission->getAttribute('seat_category')),
            registrationId: $registrationId,
            registrationShortId: $registrationId === null ? null : strtoupper(substr($registrationId, -8)),
            registrationStatus: self::nullableString($admission->getAttribute('registration_status')),
            checkIn: $direction === null || $scannedAt === null
                ? AttendeeCheckInStateData::never($lastKnown)
                : AttendeeCheckInStateData::ofLatest(
                    $direction,
                    // A plain `timestamp` column read without the model's
                    // cast: the digits are the application's zone (UTC).
                    CarbonImmutable::parse($scannedAt, (string) config('app.timezone'))->toIso8601String(),
                    self::nullableString($admission->getAttribute('last_checkpoint_kind')),
                    $lastKnown,
                ),
            canCheckIn: $actions['canCheckIn'],
            canCheckOut: $actions['canCheckOut'],
            owedDoorChecks: $actions['owedDoorChecks'],
            serial: $admission->serial,
        );
    }

    /**
     * The seat column: the ticket's own place, worded with its row when it is
     * in one ("Reihe 3, Platz 4"); a row ticket whose holder has not picked
     * says "Reihe 3 – Platz noch nicht gewählt" instead of listing the row's
     * places (ADR-0090, #615); anything else is the places as they were.
     */
    private static function seatWords(Admission $admission): ?string
    {
        $label = self::nullableString($admission->getAttribute('seat_label'));

        if ((int) $admission->getAttribute('has_own_seat') === 1) {
            return $label === null ? null : SeatWording::picked(self::nullableString($admission->getAttribute('seat_row_label')), $label);
        }

        $unboundRow = self::nullableString($admission->getAttribute('unbound_row_label'));

        return $unboundRow === null ? $label : SeatWording::unpicked($unboundRow);
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}

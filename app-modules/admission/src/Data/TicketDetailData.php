<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The ticket detail page (attendee-list design §4.4, D-ATT-05), built by
 * `Support\BuildTicketDetail` from Admission's own tables and read models
 * only (ADR-0004).
 *
 * - `ticketType` is the registration type as `RegistrationSummary` knows it,
 *   else the admission's `role` — the attendee list's rule.
 * - The registration fields are null for a crew ticket, which has none.
 * - `doorChecks` is every stamped `entry_conditions` entry with its latest
 *   recorded outcome; `history` is every check-in row, oldest first.
 * - `badgeUrl` is the console route of the A6 badge PDF, set only for a
 *   viewer holding `admission.print-badge` (since #759, D-BDG-27, not the old
 *   per-event template badge, which is gone).
 * - `labelAllowed` and `a6Allowed` are what the badge rules say for this ticket;
 *   the console prints either way (D-BDG-26) and shows a notice when they say
 *   no, because the print is then logged as an exception.
 * - `canPrintBadge` is true only for a viewer holding `admission.print-badge`
 *   who may act on this ticket; it gates the console's badge buttons.
 * - `canCheckIn`, `canCheckOut` and `owedDoorChecks` follow the list's own
 *   rule (`AttendeeRowData::admits()`, `Support\LatestAcceptedCheckIn` on
 *   the current event day, `Support\OwedDoorChecks`).
 * - `locks` (ADR-0085) are what holds the ticket in another module's name,
 *   oldest first: while there is one its holder cannot change.
 */
#[TypeScript]
final class TicketDetailData extends Data
{
    /**
     * @param  list<TicketDoorCheckData>  $doorChecks
     * @param  list<CheckInHistoryRowData>  $history
     * @param  list<DoorCheckData>  $owedDoorChecks
     * @param  list<AdmissionLockData>  $locks
     * @param  list<BadgeIssuanceRowData>  $issuances
     * @param  list<LabelStationOptionData>  $labelStations
     */
    public function __construct(
        public readonly string $admissionId,
        public readonly string $reference,
        public readonly string $state,
        public readonly string $role,
        public readonly ?string $validFrom,
        public readonly ?string $validUntil,
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly ?string $holderUserId,
        public readonly ?string $holderName,
        public readonly ?string $holderUsername,
        public readonly ?string $buyerUserId,
        public readonly ?string $buyerName,
        public readonly ?string $buyerUsername,
        public readonly string $ticketType,
        public readonly ?string $registrationId,
        public readonly ?string $registrationShortId,
        public readonly ?string $registrationTypeName,
        public readonly ?string $registrationStatus,
        #[DataCollectionOf(TicketDoorCheckData::class)]
        public readonly array $doorChecks,
        #[DataCollectionOf(CheckInHistoryRowData::class)]
        public readonly array $history,
        /** The A6 badge for the console to print (#759); null until the ticket's rules give one, and without `print-badge`. */
        public readonly ?string $badgeUrl,
        public readonly bool $canPrintBadge,
        public readonly bool $canCheckIn,
        public readonly bool $canCheckOut,
        #[DataCollectionOf(DoorCheckData::class)]
        public readonly array $owedDoorChecks,
        #[DataCollectionOf(AdmissionLockData::class)]
        public readonly array $locks = [],
        /** What the rules say about this ticket (#759, D-BDG-26): the console may print either way, and says so when they say no. */
        public readonly bool $labelAllowed = true,
        public readonly bool $a6Allowed = false,
        /** The ticket's badge ledger, oldest first (#759, D-BDG-25). */
        #[DataCollectionOf(BadgeIssuanceRowData::class)]
        public readonly array $issuances = [],
        /** Usable label stations of the event for the reprint button (#655); empty without `print-badge`. */
        #[DataCollectionOf(LabelStationOptionData::class)]
        public readonly array $labelStations = [],
        /** The ticket's running number among the event's tickets (#824); null for a ticket issued before numbering. */
        public readonly ?int $serial = null,
    ) {}
}

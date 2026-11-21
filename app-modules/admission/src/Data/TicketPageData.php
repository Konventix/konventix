<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Everything the ticket page shows about one admission (#292 §4.4): the
 * event band from this module's own event summary, the holder from its
 * people read model, the seat from `admission_seats`, and the scan code
 * as inline SVG of the admission's *current* KVX1 token (ADR-0061 — the
 * same credential the PDF prints, never a second one).
 *
 * The holder is a handle (ADR-0065): `@username` on screen, null for an
 * unassigned ticket or a person the projection has no handle for yet.
 * The PDF — a document — keeps the display name.
 *
 * The event's times are sent as the instants the organizer's wall clock is in
 * the event's zone (ADR-0027) — ISO 8601 with the zone's offset, beside the
 * zone's name — and worded by the browser (`formatEventRange()`, ADR-0088).
 * The validity range stays a string in the operator's format, as the PDF
 * prints it; the PDF words the event's time itself, in the holder's language
 * (`OperatorDateTimeFormat::wordedRange()`).
 */
#[TypeScript]
final class TicketPageData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $eventId,
        public readonly ?string $eventName,
        public readonly ?string $eventSlug,
        public readonly ?string $eventStartsAt,
        public readonly ?string $eventEndsAt,
        public readonly ?string $eventTimezone,
        public readonly ?string $venueLabel,
        public readonly ?string $bannerUrl,
        public readonly ?string $bannerAlt,
        public readonly string $role,
        public readonly string $state,
        public readonly string $validRange,
        public readonly ?string $holderUsername,
        public readonly bool $isHolder,
        public readonly bool $isManager,
        public readonly bool $checkedIn,
        public readonly string $qrSvg,
        public readonly string $doorCode,
        public readonly ?TicketSeatData $seat,
        /** Set for the registration's buyer only (#316); null for a mere holder and for a staff ticket. */
        public readonly ?string $registrationId,
        /**
         * The manager's assign row (#650) while nobody holds the ticket, so the page can
         * offer "This one is mine" / "Invite"; null for a holder, a held ticket or no registration.
         */
        public readonly ?TicketManagerData $assign = null,
        /** The banner's `srcset` (`MediaLibrary::srcsetFor()`, #653); null renders the plain `bannerUrl`. */
        public readonly ?string $bannerSrcset = null,
        /** The holder's label settings (#655); null for a manager who is not the holder. */
        public readonly ?TicketBadgeData $badge = null,
        /** What the visitor gets at the entrance, and the A6 download where allowed (#759). */
        public readonly ?TicketHandoutData $handout = null,
        /** The collector number among the event's tickets (#824); null for a ticket issued before numbering. */
        public readonly ?int $serial = null,
        /** The number as the ticket words it, "SX32 · Nr. 0042" (`Support\TicketSerial`); null without a serial. */
        public readonly ?string $serialLabel = null,
    ) {}
}

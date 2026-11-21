<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\TicketBadgeData;
use Konventix\Admission\Data\TicketHandoutData;
use Konventix\Admission\Data\TicketManagerData;
use Konventix\Admission\Data\TicketPageData;
use Konventix\Admission\Documents\TicketQr;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Labels\BadgeFieldsResolver;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Tokens\IssueAdmissionToken;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * One ticket on screen (#292 §4.5) for an admission `OwnAdmissionQuery`
 * already found for the viewer — its holder or its buyer: the event band
 * with the banner, the holder band with the scan code, the seat, and the
 * ways out — PDF, calendar, seat picker. The reads here hang off that row
 * and are this module's own read models; `TicketPageController` names no
 * model (ADR-0015 step 2).
 *
 * `current()`, never `rotate()`: opening the page must not change the code
 * already printed (`.ai/rules/tickets.md`). The one-time mint for an
 * admission that never had a token is a service write behind the Query
 * that found the row, not an operation the viewer performs (addendum §3.1).
 *
 * The holder is a handle (ADR-0065): the page shows `@username`, the PDF
 * the display name.
 */
final class BuildTicketPage
{
    public function __construct(
        private readonly IssueAdmissionToken $tokens,
        private readonly TicketQr $qr,
        private readonly OperatorDateTimeFormat $dates,
        private readonly MediaLibrary $media,
        private readonly SlotRegistry $slots,
        private readonly TicketSeats $seats,
        private readonly BuildTicketManager $manager,
        private readonly BadgeFieldsResolver $badgeFields,
        private readonly BadgePolicy $badgePolicy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Admission $admission, string $viewerUserId): array
    {
        $isHolder = $admission->holder_user_id === $viewerUserId;
        $isManager = $admission->buyer_user_id === $viewerUserId;

        $event = EventSummary::query()->where('event_id', $admission->event_id)->first();
        $bannerMediaId = $event?->ticketImageOrBannerMediaId();
        $banner = $bannerMediaId === null ? null : $this->media->referenceFor($bannerMediaId);
        $holder = $admission->holder_user_id === null ? null : Person::query()->find($admission->holder_user_id);
        $seat = $this->seats->for([$admission])[$admission->id] ?? null;
        $checkedIn = CheckIn::query()
            ->where('admission_id', $admission->id)
            ->standing()
            ->exists();

        return (new TicketPageData(
            id: $admission->id,
            eventId: $admission->event_id,
            eventName: $event?->name,
            eventSlug: $event?->slug,
            eventStartsAt: $event?->startsAtInstant()?->toIso8601String(),
            eventEndsAt: $event?->endsAtInstant()?->toIso8601String(),
            eventTimezone: $event?->timezone,
            venueLabel: $event?->venue_label,
            bannerUrl: $banner['url'] ?? null,
            bannerAlt: $banner['altText'] ?? $event?->name,
            bannerSrcset: $bannerMediaId === null ? null : $this->media->srcsetFor($bannerMediaId),
            role: str_replace('_', ' ', $admission->role),
            state: $admission->state->value,
            validRange: $this->validRangeFor($admission),
            holderUsername: $holder?->username,
            isHolder: $isHolder,
            isManager: $isManager,
            checkedIn: $checkedIn,
            qrSvg: $this->qr->svg($this->tokens->current($admission)),
            doorCode: TicketReference::of($admission->id),
            seat: $seat,
            // The manager's way back to the registration, and the only key
            // to its combined file (#316): a holder who did not buy the
            // ticket gets null, so the page cannot even name the bundle
            // route `TicketDownloadController::buyer()` would refuse them.
            registrationId: $isManager ? $admission->registration_id : null,
            assign: $isManager ? $this->assignFor($admission, $viewerUserId) : null,
            badge: $isHolder && $this->badgePolicy->labelFor($admission) ? $this->badgeFor($admission, $holder?->username) : null,
            handout: $this->handoutFor($admission),
            serial: $admission->serial,
            serialLabel: TicketSerial::label($admission->serial, $event?->slug),
        ))->toArray() + [
            // Resources decides who may pick the seat (§6.3) and contributes
            // the button through this slot — Admission never asks its
            // tables (ADR-0004, ADR-0003 enforcement point 3).
            'slots' => $this->slots->for('admission.ticket.show', ['admissionId' => $admission->id])
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
        ];
    }

    /**
     * The ticket manager's row for this one ticket, while nobody holds it
     * (#650): the same row, endpoints
     * and Actions as the registration page, so a buyer who landed here from
     * "My tickets" can claim it or invite someone without hunting for the
     * registration. Null for a ticket somebody holds (the holder and a
     * manager of a handed-on ticket see no assign prompt) and for one without
     * a registration (a staff ticket has no buyer to manage it).
     *
     * A closed event (D-ADM-10, ADR-0092) still gets the row: it carries
     * `eventClosed` and the row then offers no action, only the status.
     */
    private function assignFor(Admission $admission, string $viewerUserId): ?TicketManagerData
    {
        if ($admission->holder_user_id !== null || $admission->registration_id === null) {
            return null;
        }

        $manager = $this->manager->handle($admission->registration_id, $viewerUserId);
        $row = collect($manager?->admissions)->first(fn ($candidate): bool => $candidate->id === $admission->id);

        if ($manager === null || $row === null) {
            return null;
        }

        return new TicketManagerData(
            registrationId: $manager->registrationId,
            ticketCount: 1,
            holdsOne: $manager->holdsOne,
            eventClosed: $manager->eventClosed,
            admissions: [$row],
        );
    }

    /**
     * What the visitor gets, shown to the holder and the buyer alike; null
     * where nothing is handed out, so a brand that never set the rules shows
     * nothing new (#759).
     */
    private function handoutFor(Admission $admission): ?TicketHandoutData
    {
        $handout = $this->badgePolicy->handoutFor($admission);

        if ($admission->state === AdmissionState::Revoked || ! $handout['configured'] || (! $handout['label'] && $handout['a6'] === 'none')) {
            return null;
        }

        $download = $handout['a6'] !== 'none' && $this->badgePolicy->a6Allows($admission, BadgeRoute::Download);

        return new TicketHandoutData(
            $handout['label'],
            $handout['a6'],
            $download ? route('admission.tickets.badge-pdf', ['admission' => $admission->id], absolute: false) : null,
        );
    }

    private function badgeFor(Admission $admission, ?string $username): TicketBadgeData
    {
        return TicketBadgeData::of(
            $this->badgeFields->selectionFor($admission),
            $username !== null && $username !== '',
            $this->badgeFields->isCrew($admission),
            $this->badgeFields->modesFor($admission),
        );
    }

    private function validRangeFor(Admission $admission): string
    {
        if ($admission->valid_from === null || $admission->valid_until === null) {
            return __('All event days');
        }

        return $this->dates->date($admission->valid_from).' – '.$this->dates->date($admission->valid_until);
    }
}

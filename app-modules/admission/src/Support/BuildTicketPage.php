<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\TicketPageData;
use Konventix\Admission\Data\TicketSeatData;
use Konventix\Admission\Documents\TicketQr;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionSeat;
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
        $seat = AdmissionSeat::query()->where('admission_id', $admission->id)->first();
        $checkedIn = CheckIn::query()
            ->where('admission_id', $admission->id)
            ->standing()
            ->exists();

        return (new TicketPageData(
            id: $admission->id,
            eventId: $admission->event_id,
            eventName: $event?->name,
            eventSlug: $event?->slug,
            eventWhen: $this->eventWhenFor($event),
            venueLabel: $event?->venue_label,
            bannerUrl: $banner['url'] ?? null,
            bannerAlt: $banner['altText'] ?? $event?->name,
            role: str_replace('_', ' ', $admission->role),
            state: $admission->state->value,
            validRange: $this->validRangeFor($admission),
            holderUsername: $holder?->username,
            isHolder: $isHolder,
            isManager: $isManager,
            checkedIn: $checkedIn,
            qrSvg: $this->qr->svg($this->tokens->current($admission)),
            doorCode: TicketReference::of($admission->id),
            seat: $seat === null ? null : new TicketSeatData(
                bookingId: $seat->booking_id,
                placeRef: $seat->place_ref,
                placeLabel: $seat->place_label,
            ),
            // The manager's way back to the registration, and the only key
            // to its combined file (#316): a holder who did not buy the
            // ticket gets null, so the page cannot even name the bundle
            // route `TicketDownloadController::buyer()` would refuse them.
            registrationId: $isManager ? $admission->registration_id : null,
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
     * Wall clock as stored (ADR-0027), never converted — the same two
     * columns `TicketDocumentRenderer::eventWhenFor()` prints.
     */
    private function eventWhenFor(?EventSummary $event): ?string
    {
        if ($event === null || $event->starts_at === null || $event->ends_at === null) {
            return null;
        }

        return sprintf(
            '%s – %s (%s)',
            $this->dates->dateTime($event->starts_at),
            $this->dates->dateTime($event->ends_at),
            $event->timezone,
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

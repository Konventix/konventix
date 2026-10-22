<?php

declare(strict_types=1);

namespace Konventix\Competition\Teams;

use Konventix\Competition\Data\UnnamedTicketData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\EventSummary;

/**
 * "Dieses Ticket mir zuweisen" (D-CMP-49). A booking's tickets have no
 * holder until somebody is named on them, and only a ticket in one's own
 * name opens the signup (D-CMP-40) — so a person who bought their own ticket
 * and never said "this one is mine" is refused without knowing why. The
 * signup page and the join form ask this reader and, where it answers, offer
 * one click on Admission's existing `admission.holder.store` ("this one is
 * mine", `AssignHolder`); the response comes back to the page, and the
 * signup continues from there. Nothing is assigned automatically and
 * Competition writes nothing: Admission alone decides whether the buyer may
 * name themselves.
 *
 * The offer stands when the person holds no valid ticket for the event (the
 * gate, `EligibleRegistration::userMayEnter()`) and bought one that is still
 * unnamed (`AdmissionPresence::unnamedTicketsBoughtBy()`, Competition's own
 * read model of Admission's events, ADR-0004). It is a hint, never a
 * decision: the read model follows Admission's events, and the click asks
 * Admission itself.
 */
final class UnnamedTicketOffer
{
    /** Lifecycle states of an event whose tournaments may still take players. */
    private const array OPEN_EVENT_STATES = ['published', 'running'];

    /**
     * The admission to offer on a competition's page, or null.
     */
    public function forCompetition(Competition $competition, string $userId): ?string
    {
        if (EligibleRegistration::userMayEnter($competition->brand_id, $competition->event_id, $userId)) {
            return null;
        }

        return AdmissionPresence::unnamedTicketsBoughtBy($competition->brand_id, [$competition->event_id], $userId)[$competition->event_id] ?? null;
    }

    /**
     * The join form's offers: one per event of this brand that still runs
     * tournaments, where the person bought an unnamed ticket and holds none.
     * The code they are about to type is not looked at — which team it opens
     * stays the Action's business, so a guessed code learns nothing here.
     *
     * @return list<UnnamedTicketData>
     */
    public function onBrand(string $brandId, string $userId): array
    {
        $events = EventSummary::withoutBrandScope()
            ->forBrand($brandId)
            ->whereNotNull('name')
            ->whereIn('state', self::OPEN_EVENT_STATES)
            ->whereIn('event_id', Competition::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereNotIn('status', [
                    CompetitionStatus::Draft->value,
                    CompetitionStatus::Finished->value,
                    CompetitionStatus::Cancelled->value,
                ])
                ->select('event_id'))
            ->orderBy('starts_at')
            ->orderBy('event_id')
            ->get(['event_id', 'name'])
            ->pluck('name', 'event_id');

        if ($events->isEmpty()) {
            return [];
        }

        $tickets = AdmissionPresence::unnamedTicketsBoughtBy($brandId, array_values(array_map(strval(...), $events->keys()->all())), $userId);
        $offers = [];

        foreach ($events as $eventId => $name) {
            $admissionId = $tickets[(string) $eventId] ?? null;

            if ($admissionId === null || EligibleRegistration::userMayEnter($brandId, (string) $eventId, $userId)) {
                continue;
            }

            $offers[] = new UnnamedTicketData(admissionId: $admissionId, eventName: (string) $name);
        }

        return $offers;
    }
}

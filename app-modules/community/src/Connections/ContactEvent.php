<?php

declare(strict_types=1);

namespace Konventix\Community\Connections;

use Carbon\CarbonInterface;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Community\Models\EventSummary;

/**
 * The event a connection "was made at" (#655, D-BDG-05): the contact list is
 * grouped by it ("met at SX31").
 *
 * **The rule.** Of the events on the brand where both people hold a CONFIRMED
 * participation, taken from Community's own `community_event_participations`
 * read model (ADR-0004), an ongoing one wins (not concluded or cancelled, and
 * `now` inside its window); otherwise the most recent, which is the one that
 * starts last, an event whose window is not known yet sorting after the ones
 * that are known. `null` when they share none: the connection then lands in
 * the list's "elsewhere" group.
 *
 * It is evaluated once, when the connection is accepted, and stored: a later
 * event they both attend does not move an old contact.
 */
final class ContactEvent
{
    public function between(string $brandId, string $userA, string $userB, ?CarbonInterface $now = null): ?string
    {
        $now ??= now();

        $sharedEventIds = CommunityEventParticipation::withoutBrandScope()
            ->forBrand($brandId)
            ->where('user_id', $userA)
            ->where('confirmed', true)
            ->whereIn('event_id', CommunityEventParticipation::withoutBrandScope()
                ->forBrand($brandId)
                ->where('user_id', $userB)
                ->where('confirmed', true)
                ->select('event_id'))
            ->distinct()
            ->pluck('event_id')
            ->all();

        if ($sharedEventIds === []) {
            return null;
        }

        $summaries = EventSummary::withoutBrandScope()
            ->forBrand($brandId)
            ->whereIn('event_id', $sharedEventIds)
            ->get();

        $ongoing = $summaries
            ->filter(fn (EventSummary $summary): bool => $summary->closed_at === null
                && $summary->starts_at !== null
                && $summary->ends_at !== null
                && $summary->starts_at->lessThanOrEqualTo($now)
                && $summary->ends_at->greaterThanOrEqualTo($now))
            ->sortByDesc(fn (EventSummary $summary): int => $summary->starts_at?->getTimestamp() ?? 0)
            ->first();

        if ($ongoing instanceof EventSummary) {
            return $ongoing->event_id;
        }

        $latest = $summaries
            ->sortByDesc(fn (EventSummary $summary): int => $summary->starts_at?->getTimestamp() ?? $summary->created_at?->getTimestamp() ?? 0)
            ->first();

        // A shared participation whose event has no summary (a replay not yet
        // run) still names the event; the list shows it without a name.
        return $latest instanceof EventSummary ? $latest->event_id : (string) $sharedEventIds[0];
    }
}

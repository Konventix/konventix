<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Queries;

use Carbon\CarbonInterface;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * D-SPO-04, the one visibility rule, for every public surface: the hub
 * card, the event page section and both page blocks read their sponsors
 * here and nowhere else.
 *
 * Runs on a brand request: `BrandScope` keeps every query to the ambient
 * brand, so a stale or foreign id resolves to nothing rather than to
 * another brand's sponsor.
 */
final class VisibleSponsors
{
    /**
     * The event's chosen sponsors in its order: the active ones, and every
     * one of them once the event has ended. An event Sponsoring has no
     * summary of (announced before the deploy, never backfilled) has not
     * ended as far as this rule knows.
     *
     * @return list<Sponsor>
     */
    public function forEvent(string $eventId, CarbonInterface $now): array
    {
        $summary = EventSummary::query()->where('event_id', $eventId)->first();
        $ended = $summary !== null && $summary->hasEndedAt($now);

        /** @var list<string> $sponsorIds */
        $sponsorIds = EventSponsor::query()
            ->where('event_id', $eventId)
            ->orderBy('position')
            ->pluck('sponsor_id')
            ->map(strval(...))
            ->all();

        return $this->inOrder($sponsorIds, activeOnly: ! $ended);
    }

    /**
     * A block's sponsors: it has no event, so active sponsors only, in the
     * order the block stores them.
     *
     * @param  list<string>  $sponsorIds
     * @return list<Sponsor>
     */
    public function activeAmong(array $sponsorIds): array
    {
        return $this->inOrder($sponsorIds, activeOnly: true);
    }

    /**
     * @param  list<string>  $sponsorIds
     * @return list<Sponsor>
     */
    private function inOrder(array $sponsorIds, bool $activeOnly): array
    {
        if ($sponsorIds === []) {
            return [];
        }

        $sponsors = Sponsor::query()
            ->whereKey($sponsorIds)
            ->when($activeOnly, fn ($query) => $query->where('active', true))
            ->get()
            ->keyBy(fn (Sponsor $sponsor): string => (string) $sponsor->getKey());

        $ordered = [];

        foreach ($sponsorIds as $sponsorId) {
            $sponsor = $sponsors->get($sponsorId);

            if ($sponsor instanceof Sponsor) {
                $ordered[] = $sponsor;
            }
        }

        return $ordered;
    }
}

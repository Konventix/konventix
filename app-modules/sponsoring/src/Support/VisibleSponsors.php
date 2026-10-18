<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

use Carbon\CarbonInterface;
use Konventix\Sponsoring\Models\CompetitionSponsor;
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
 *
 * The competition reads (competition sponsors and prizes design D-CSP-05)
 * pin the brand they are given instead, because Platform's `SponsorDisplay`
 * is asked from any host.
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
        /** @var list<string> $sponsorIds */
        $sponsorIds = EventSponsor::query()
            ->where('event_id', $eventId)
            ->orderBy('position')
            ->pluck('sponsor_id')
            ->map(strval(...))
            ->all();

        return $this->inOrder($sponsorIds, activeOnly: ! $this->hasEnded(null, $eventId, $now));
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
     * Sponsors something of an event names — a competition prize — in the
     * order given: the active ones, and every one once the event has ended
     * (D-SPO-04 for D-CSP-05). Pinned to `$brandId`, so another brand's id
     * resolves to nothing on any host.
     *
     * @param  list<string>  $sponsorIds
     * @return list<Sponsor>
     */
    public function amongForEvent(string $brandId, string $eventId, array $sponsorIds, CarbonInterface $now): array
    {
        return $this->inOrder(
            array_values(array_unique($sponsorIds)),
            activeOnly: ! $this->hasEnded($brandId, $eventId, $now),
            brandId: $brandId,
        );
    }

    /**
     * Each competition's chosen sponsors in its order, by the same rule,
     * keyed by competition id; every requested id is a key.
     *
     * @param  list<string>  $competitionIds
     * @return array<string, list<Sponsor>>
     */
    public function forCompetitions(string $brandId, string $eventId, array $competitionIds, CarbonInterface $now): array
    {
        /** @var array<string, list<Sponsor>> $result */
        $result = array_fill_keys($competitionIds, []);

        if ($competitionIds === []) {
            return $result;
        }

        $rows = CompetitionSponsor::withoutBrandScope()
            ->forBrand($brandId)
            ->whereIn('competition_id', $competitionIds)
            ->orderBy('competition_id')
            ->orderBy('position')
            ->get(['competition_id', 'sponsor_id']);

        $sponsors = Sponsor::withoutBrandScope()
            ->forBrand($brandId)
            ->whereKey($rows->pluck('sponsor_id')->unique()->values()->all())
            ->when(! $this->hasEnded($brandId, $eventId, $now), fn ($query) => $query->where('active', true))
            ->get()
            ->keyBy(fn (Sponsor $sponsor): string => (string) $sponsor->getKey());

        foreach ($rows as $row) {
            $sponsor = $sponsors->get($row->sponsor_id);

            if ($sponsor instanceof Sponsor) {
                $result[$row->competition_id][] = $sponsor;
            }
        }

        return $result;
    }

    /**
     * An event Sponsoring has no summary of has not ended as far as this
     * rule knows. Without a brand the ambient scope applies.
     */
    private function hasEnded(?string $brandId, string $eventId, CarbonInterface $now): bool
    {
        $query = $brandId === null
            ? EventSummary::query()
            : EventSummary::withoutBrandScope()->forBrand($brandId);
        $summary = $query->where('event_id', $eventId)->first();

        return $summary !== null && $summary->hasEndedAt($now);
    }

    /**
     * @param  list<string>  $sponsorIds
     * @return list<Sponsor>
     */
    private function inOrder(array $sponsorIds, bool $activeOnly, ?string $brandId = null): array
    {
        if ($sponsorIds === []) {
            return [];
        }

        $query = $brandId === null
            ? Sponsor::query()
            : Sponsor::withoutBrandScope()->forBrand($brandId);

        $sponsors = $query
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

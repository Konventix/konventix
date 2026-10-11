<?php

declare(strict_types=1);

namespace Konventix\Competition\Prizes;

use Carbon\CarbonInterface;
use Konventix\Competition\Data\PrizeData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Platform\Data\SponsorDisplayData;
use Konventix\Platform\Sponsors\SponsorDisplay;

/**
 * What a public surface shows of a competition's prizes and sponsors
 * (competition sponsors and prizes design §5): the competition page, the
 * tournament overview, the live hub card and the "Competition prizes"
 * block all read here, so they cannot disagree.
 *
 * D-CSP-05: nothing for a draft (`isPubliclyVisible()`, ruling R4); a
 * prize's sponsor and a competition's sponsors as Platform's
 * `SponsorDisplay` answers for the competition's event — Sponsoring's
 * visibility rule, or nothing where Sponsoring is off. Competitions are
 * grouped by brand and event so each group costs one sponsor lookup.
 * Brand-pinned throughout, so it answers the same on any host.
 */
final class PrizeShowcase
{
    public function __construct(
        private readonly SponsorDisplay $sponsors,
        private readonly PrizePictures $pictures,
    ) {}

    /**
     * @param  list<Competition>  $competitions
     * @return array<string, list<PrizeData>> keyed by competition id; every competition is a key
     */
    public function prizesFor(array $competitions, CarbonInterface $now): array
    {
        $result = [];

        foreach ($competitions as $competition) {
            $result[(string) $competition->getKey()] = [];
        }

        $shown = $this->shown($competitions);

        if ($shown === []) {
            return $result;
        }

        $rows = CompetitionPrize::withoutBrandScope()
            ->whereIn('competition_id', array_keys($shown))
            ->orderBy('competition_id')
            ->orderBy('position')
            ->get()
            ->filter(fn (CompetitionPrize $prize): bool => $prize->brand_id === $shown[$prize->competition_id]->brand_id);

        $pictures = $this->pictures->urlsOf(array_values(array_filter($rows->pluck('image_media_id')->all(), is_string(...))));

        $sponsorsByGroup = [];

        foreach ($this->groups($shown) as $key => $group) {
            $ids = array_values(array_unique(array_filter(
                $rows->whereIn('competition_id', $group['competitionIds'])->pluck('sponsor_id')->all(),
                is_string(...),
            )));

            $sponsorsByGroup[$key] = $ids === [] ? [] : $this->sponsors->forIds($group['brandId'], $group['eventId'], $ids, $now);
        }

        foreach ($rows as $prize) {
            $competition = $shown[$prize->competition_id];
            $group = $competition->brand_id.'|'.$competition->event_id;

            $result[$prize->competition_id][] = new PrizeData(
                id: (string) $prize->getKey(),
                placement: $prize->placement,
                prize: $prize->prize,
                description: $prize->description,
                imageUrl: $prize->image_media_id === null ? null : ($pictures[$prize->image_media_id] ?? null),
                sponsor: $prize->sponsor_id === null ? null : ($sponsorsByGroup[$group][$prize->sponsor_id] ?? null),
            );
        }

        return $result;
    }

    /**
     * @param  list<Competition>  $competitions
     * @return array<string, list<SponsorDisplayData>> keyed by competition id; every competition is a key
     */
    public function sponsorsFor(array $competitions, CarbonInterface $now): array
    {
        $result = [];

        foreach ($competitions as $competition) {
            $result[(string) $competition->getKey()] = [];
        }

        foreach ($this->groups($this->shown($competitions)) as $group) {
            $answered = $this->sponsors->forCompetitions($group['brandId'], $group['eventId'], $group['competitionIds'], $now);

            foreach ($group['competitionIds'] as $competitionId) {
                $result[$competitionId] = $answered[$competitionId] ?? [];
            }
        }

        return $result;
    }

    /**
     * The competitions the public may see, keyed by id.
     *
     * @param  list<Competition>  $competitions
     * @return array<string, Competition>
     */
    private function shown(array $competitions): array
    {
        $shown = [];

        foreach ($competitions as $competition) {
            if ($competition->status->isPubliclyVisible()) {
                $shown[(string) $competition->getKey()] = $competition;
            }
        }

        return $shown;
    }

    /**
     * @param  array<string, Competition>  $shown
     * @return array<string, array{brandId: string, eventId: string, competitionIds: list<string>}>
     */
    private function groups(array $shown): array
    {
        $groups = [];

        foreach ($shown as $competitionId => $competition) {
            $key = $competition->brand_id.'|'.$competition->event_id;
            $groups[$key] ??= ['brandId' => $competition->brand_id, 'eventId' => $competition->event_id, 'competitionIds' => []];
            $groups[$key]['competitionIds'][] = $competitionId;
        }

        return $groups;
    }
}

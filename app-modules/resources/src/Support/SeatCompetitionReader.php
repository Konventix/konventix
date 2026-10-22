<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Data\SeatCompetitionEntryData;
use Konventix\Resources\Enums\SeatCompetitionStatus;
use Konventix\Resources\Models\ResourceCompetition;
use Konventix\Resources\Models\ResourceCompetitionEntrant;

/**
 * Which competitions of an event the people on its seats play in, and how
 * far each has come (F3d, D-RES-05) — the team and status overlays of the
 * organiser's plan view. Reads Resources' own read models only
 * (`ProjectCompetition`, `ProjectCompetitionEntrant`, ADR-0004), two queries
 * per call whatever the number of seats: the event's entries are a few
 * hundred rows at most, matched to the occupants in memory.
 *
 * No capability of its own: the caller (`PlanConsoleReader::occupancy()` on
 * the plan view's path) already proved `view-resources` for the plan. Runs on
 * the admin host, so both queries escape `BrandScope`.
 */
final class SeatCompetitionReader
{
    /**
     * The entries of each of `$userIds` at the event, most current first
     * (`SeatCompetitionStatus::rank()`, then the competition's name).
     *
     * @param  list<string>  $userIds
     * @return array<string, list<SeatCompetitionEntryData>> by user id; a person in no competition is absent
     */
    public function entriesFor(string $brandId, string $eventId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $wanted = array_fill_keys($userIds, true);

        $entrants = ResourceCompetitionEntrant::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->orderBy('id')
            ->get();

        if ($entrants->isEmpty()) {
            return [];
        }

        $competitions = ResourceCompetition::withoutBrandScope()
            ->whereIn('id', $entrants->pluck('competition_id')->unique()->values()->all())
            ->get()
            ->keyBy('id');

        /** @var array<string, list<SeatCompetitionEntryData>> $byUser */
        $byUser = [];

        foreach ($entrants as $entrant) {
            /** @var ResourceCompetition|null $competition */
            $competition = $competitions->get($entrant->competition_id);
            $entry = new SeatCompetitionEntryData(
                competitionId: $entrant->competition_id,
                competitionName: $competition?->name,
                teamName: $entrant->team_name,
                status: self::statusOf($entrant, $competition),
            );

            foreach (array_unique($entrant->member_user_ids) as $userId) {
                if (isset($wanted[$userId])) {
                    $byUser[$userId][] = $entry;
                }
            }
        }

        foreach ($byUser as $userId => $entries) {
            usort($entries, static fn (SeatCompetitionEntryData $a, SeatCompetitionEntryData $b): int => [$a->status->rank(), mb_strtolower($a->competitionName ?? ''), $a->competitionId]
                <=> [$b->status->rank(), mb_strtolower($b->competitionName ?? ''), $b->competitionId]);
            $byUser[$userId] = $entries;
        }

        return $byUser;
    }

    /**
     * An entry that left says so whatever became of the competition; one
     * that stands takes the competition's phase once it is being played or is
     * over; before that it is the entry's own state. A competition the
     * projection has not heard of yet reads as one still forming.
     */
    public static function statusOf(ResourceCompetitionEntrant $entrant, ?ResourceCompetition $competition): SeatCompetitionStatus
    {
        return match (true) {
            $entrant->state === ResourceCompetitionEntrant::STATE_DISQUALIFIED => SeatCompetitionStatus::Disqualified,
            $entrant->state === ResourceCompetitionEntrant::STATE_WITHDRAWN => SeatCompetitionStatus::Withdrawn,
            $competition?->status === ResourceCompetition::STATUS_CANCELLED => SeatCompetitionStatus::Cancelled,
            $competition?->status === ResourceCompetition::STATUS_FINISHED => SeatCompetitionStatus::Finished,
            $competition?->status === ResourceCompetition::STATUS_RUNNING => SeatCompetitionStatus::Playing,
            $entrant->state === ResourceCompetitionEntrant::STATE_CHECKED_IN => SeatCompetitionStatus::CheckedIn,
            $entrant->state === ResourceCompetitionEntrant::STATE_INCOMPLETE => SeatCompetitionStatus::Incomplete,
            default => SeatCompetitionStatus::Entered,
        };
    }
}

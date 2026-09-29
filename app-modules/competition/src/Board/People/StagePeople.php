<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\People;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Konventix\Competition\Data\BoardStagePersonData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\Stage;

/**
 * The People tab (board design §7.4): the block's active entrants with
 * their rosters, where each person is (live or due in **another**
 * competition of the event, else free) and how many of this block's open
 * matches with both sides known wait on them. Names through
 * `ParticipantProfile`, never Identity (§5.3). Never stored.
 */
final class StagePeople
{
    /**
     * @return list<BoardStagePersonData>
     */
    public function for(Stage $stage, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        /** @var Competition $competition */
        $competition = Competition::withoutBrandScope()->where('brand_id', $stage->brand_id)->findOrFail($stage->competition_id);
        $drawn = $stage->isGenerated() && ! $stage->isLeaderboard() ? array_map(strval(...), $stage->drawn_entrant_ids ?? []) : null;

        $entrants = Entrant::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('competition_id', $stage->competition_id)
            ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value])
            ->when($drawn !== null, fn ($query) => $query->whereIn('id', $drawn))
            ->get();

        $teams = CompetitionTeam::withoutBrandScope()->where('brand_id', $stage->brand_id)->whereIn('id', $entrants->pluck('competition_team_id'))->pluck('name', 'id');
        $members = CompetitionTeamMember::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->whereIn('competition_team_id', $entrants->pluck('competition_team_id'))
            ->get(['competition_team_id', 'user_id']);
        $names = ParticipantProfile::displayNamesFor(array_values(array_map(strval(...), $members->pluck('user_id')->all())));
        $holds = $this->holdsUp($stage);
        $elsewhere = $this->elsewhere($competition, array_values($members->pluck('user_id')->map(strval(...))->all()), $now);

        $people = [];

        foreach ($entrants as $entrant) {
            foreach ($members->where('competition_team_id', $entrant->competition_team_id) as $member) {
                $userId = (string) $member->user_id;
                $people[] = new BoardStagePersonData(
                    userId: $userId,
                    name: $names[$userId] ?? '—',
                    entrantId: (string) $entrant->id,
                    teamName: (string) ($teams[$entrant->competition_team_id] ?? '—'),
                    whereabouts: $elsewhere[$userId]['status'] ?? 'free',
                    whereCompetitionName: $elsewhere[$userId]['competition'] ?? null,
                    holdsUp: $holds[(string) $entrant->id] ?? 0,
                );
            }
        }

        usort($people, static fn (BoardStagePersonData $a, BoardStagePersonData $b): int => [$b->holdsUp, $a->teamName, $a->name] <=> [$a->holdsUp, $b->teamName, $b->name]);

        return $people;
    }

    /**
     * @return array<string, int> entrant ULID => open matches here with both sides known
     */
    private function holdsUp(Stage $stage): array
    {
        $open = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->whereIn('state', [MatchState::Pending->value, MatchState::Scheduled->value, MatchState::Live->value])
            ->pluck('id');

        $holds = [];

        foreach (MatchSlot::withoutBrandScope()->where('brand_id', $stage->brand_id)->whereIn('competition_match_id', $open)->get()->groupBy('competition_match_id') as $slots) {
            $sides = $slots->pluck('entrant_id')->filter();

            if ($sides->count() === 2) {
                foreach ($sides as $entrantId) {
                    $holds[(string) $entrantId] = ($holds[(string) $entrantId] ?? 0) + 1;
                }
            }
        }

        return $holds;
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, array{status: string, competition: string}>
     */
    private function elsewhere(Competition $competition, array $userIds, CarbonImmutable $now): array
    {
        /** @var Collection<string, string> $others */
        $others = Competition::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('event_id', $competition->event_id)
            ->whereKeyNot($competition->getKey())
            ->pluck('name', 'id');

        $matches = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_id', $others->keys())
            ->where(fn ($query) => $query
                ->where('state', MatchState::Live->value)
                ->orWhere(fn ($due) => $due
                    ->whereIn('state', [MatchState::Pending->value, MatchState::Scheduled->value])
                    ->where('scheduled_at', '<=', $now)))
            ->get(['id', 'competition_id', 'state'])
            ->keyBy('id');

        $slots = MatchSlot::withoutBrandScope()->where('brand_id', $competition->brand_id)->whereIn('competition_match_id', $matches->keys())->whereNotNull('entrant_id')->get();
        $teamOf = Entrant::withoutBrandScope()->where('brand_id', $competition->brand_id)->whereIn('id', $slots->pluck('entrant_id'))->pluck('competition_team_id', 'id');
        $membersOf = CompetitionTeamMember::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_team_id', $teamOf->values())
            ->whereIn('user_id', $userIds)
            ->get(['competition_team_id', 'user_id'])
            ->groupBy('competition_team_id');

        $where = [];

        foreach ($slots as $slot) {
            $match = $matches->get($slot->competition_match_id);
            $status = $match->state === MatchState::Live ? 'live' : 'due';

            foreach ($membersOf->get($teamOf[$slot->entrant_id] ?? '') ?? [] as $member) {
                if (($where[(string) $member->user_id]['status'] ?? null) === 'live') {
                    continue;
                }

                $where[(string) $member->user_id] = ['status' => $status, 'competition' => (string) $others[$match->competition_id]];
            }
        }

        return $where;
    }
}

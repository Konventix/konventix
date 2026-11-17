<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Board\Loading\PauseClockLoader;
use Konventix\Competition\Board\Loading\StageInputs;
use Konventix\Competition\Board\Loading\StageInputsLoader;
use Konventix\Competition\Board\Metrics\Blocking;
use Konventix\Competition\Board\Metrics\Dispersion;
use Konventix\Competition\Board\Metrics\Phases;
use Konventix\Competition\Board\Metrics\Slack;
use Konventix\Competition\Board\Metrics\StageStatusResolver;
use Konventix\Competition\Board\Metrics\WorkDone;
use Konventix\Competition\Board\People\DemandSlicer;
use Konventix\Competition\Board\People\PersonLens;
use Konventix\Competition\Data\BoardBlockData;
use Konventix\Competition\Data\BoardData;
use Konventix\Competition\Data\BoardDemandBoxData;
use Konventix\Competition\Data\BoardPauseData;
use Konventix\Competition\Data\BoardPersonData;
use Konventix\Competition\Data\BoardPersonMatchData;
use Konventix\Competition\Data\BoardPhaseData;
use Konventix\Competition\Data\BoardPlanData;
use Konventix\Competition\Data\BoardRoundData;
use Konventix\Competition\Data\BoardRowData;
use Konventix\Competition\Enums\BlockStatus;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\ScoreEntry;

/**
 * One event's board (board design §5, D-CMP-32): every competition of the
 * event except cancelled ones, each stage estimated, reconciled and
 * measured by the pure calculators. Reads only this module's tables and
 * escapes `BrandScope` on every read, naming the brand (admin host,
 * scheduler). `BoardCache` remembers the result.
 */
final class BoardProjection
{
    private const int MAX_WINDOW_DAYS = 14;

    public function __construct(
        private readonly StageInputsLoader $loader,
        private readonly CompetitionTimeline $timeline,
    ) {}

    public function for(string $brandId, string $eventId, int $boxMinutes = 30, ?CarbonImmutable $now = null): BoardData
    {
        $now ??= CarbonImmutable::now();

        $summary = EventSummary::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->first();
        $eventStart = $summary?->startsAtInstant();
        $eventEnd = $summary?->endsAtInstant();

        $competitions = Competition::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('status', '!=', CompetitionStatus::Cancelled->value)
            // CompetitionPriority's order, high first (#790); an unknown value sorts as normal.
            ->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'low' THEN 2 ELSE 1 END")
            ->orderByRaw('starts_at IS NULL')
            ->orderBy('starts_at')
            ->orderBy('name')
            ->get();

        $pauses = CompetitionPause::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->orderBy('starts_at')->get();
        $clock = new ProgressClock(array_values($pauses->map(fn (CompetitionPause $pause) => PauseClockLoader::windowOf($pause))->all()));

        $inputs = $this->loader->forCompetitions($competitions);
        $disciplines = Discipline::withoutBrandScope()->where('brand_id', $brandId)->whereIn('id', $competitions->pluck('discipline_id')->unique())->get()->keyBy('id');
        [$rosterOf, $activeByCompetition, $teamOf] = $this->rosters($brandId, $competitions);
        $busyIn = Blocking::busyIn($this->openMatches($inputs, $rosterOf, $now));
        $verified = $this->verifiedEntries($brandId, $inputs);
        $pauseActive = $clock->activePauseAt($now) !== null;

        $rows = [];
        $timelines = [];

        foreach ($competitions as $competition) {
            $stages = $inputs[(string) $competition->getKey()] ?? [];
            $discipline = $disciplines->get($competition->discipline_id);
            // Not `$discipline?->avg_match_minutes ?? ...`: Larastan mistypes
            // `Collection::get()` here as never-null, which makes the
            // nullsafe form a phpstan false positive (`nullsafe.neverNull`)
            // — an explicit null check sidesteps it without changing the
            // behaviour.
            $minutesPerMap = $discipline !== null ? $discipline->avg_match_minutes : 30;
            $disciplineName = $discipline !== null ? $discipline->name : '—';
            $timeline = $this->timeline->project($competition, $stages, $minutesPerMap, $clock, $now, $eventStart);
            $timelines[(string) $competition->getKey()] = $timeline;

            $rows[] = $this->row(
                $competition, $stages, $timeline, $disciplineName, $eventEnd, $now, $pauseActive,
                $rosterOf, $activeByCompetition[(string) $competition->getKey()] ?? [], $busyIn, $verified,
            );
        }

        [$windowStart, $windowEnd] = $this->window($eventStart, $eventEnd, $rows, $now);

        // Not `$summary?->name ?? ...`: Larastan mistypes `Builder::first()`
        // here as never-null, which makes the nullsafe form a phpstan false
        // positive (`nullsafe.neverNull`) — an explicit null check sidesteps
        // it without changing the behaviour. `name` is itself nullable on
        // the summary, so the fallback still applies once it is not null.
        $eventName = $summary !== null ? ($summary->name ?? '—') : '—';

        $lens = PersonLens::of(
            $this->lensMatches($competitions, $inputs, $timelines),
            $rosterOf,
            ParticipantProfile::displayNamesFor(array_values(array_unique(array_merge(...array_values($rosterOf) ?: [[]])))),
            $teamOf,
        );

        $demand = DemandSlicer::slice(
            $windowStart,
            $windowEnd,
            $boxMinutes,
            $this->demandRounds($competitions, $timelines, $disciplines),
            $this->personWindows($lens, $timelines),
            $clock,
        );

        return new BoardData(
            eventId: $eventId,
            brandId: $brandId,
            eventName: $eventName,
            timezone: $summary?->timezone,
            startsAt: $windowStart->toIso8601String(),
            endsAt: $windowEnd->toIso8601String(),
            now: $now->toIso8601String(),
            version: (int) CarbonImmutable::now()->getTimestampMs(),
            boxMinutes: $boxMinutes,
            rows: $rows,
            pauses: array_values($pauses->map(fn (CompetitionPause $pause): BoardPauseData => BoardPauseData::ofPause($pause))->all()),
            lens: $lens,
            demand: array_map(static fn (array $box): BoardDemandBoxData => new BoardDemandBoxData($box['startsAt']->toIso8601String(), $box['demand'], $box['collision'], $box['collisionFactor'], $box['pause']), $demand),
        );
    }

    /**
     * Every unfinished round's expected participant-minutes over its projected window (§5.4).
     *
     * @param  Collection<int, Competition>  $competitions
     * @param  array<string, TimelineResult>  $timelines
     * @param  Collection<string, Discipline>  $disciplines
     * @return list<array{startsAt: CarbonImmutable, endsAt: CarbonImmutable, participantMinutes: float}>
     */
    private function demandRounds(Collection $competitions, array $timelines, Collection $disciplines): array
    {
        $rounds = [];

        foreach ($competitions as $competition) {
            $discipline = $disciplines->get($competition->discipline_id);
            // Not `$discipline?->team_size ?? ...`: Larastan mistypes
            // `Collection::get()` here as never-null, which makes the
            // nullsafe form a phpstan false positive (`nullsafe.neverNull`)
            // — an explicit null check sidesteps it without changing the
            // behaviour.
            $teamSize = max(1, $discipline !== null ? $discipline->team_size : 1);

            foreach ($timelines[(string) $competition->getKey()]->stages as $stage) {
                foreach ($stage->rounds as $round) {
                    if ($round->finished) {
                        continue;
                    }

                    $rounds[] = [
                        'startsAt' => $round->projectedStartsAt,
                        'endsAt' => $round->projectedEndsAt,
                        'participantMinutes' => (float) ($round->estimate->shape->matchCount * 2 * $teamSize * $round->estimate->turnaround),
                    ];
                }
            }
        }

        return $rounds;
    }

    /**
     * Each lens person's open matches as the projected windows of their rounds (§5.4).
     *
     * @param  list<BoardPersonData>  $lens
     * @param  array<string, TimelineResult>  $timelines
     * @return array<string, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>
     */
    private function personWindows(array $lens, array $timelines): array
    {
        $windowOf = [];

        foreach ($timelines as $timeline) {
            foreach ($timeline->stages as $stage) {
                foreach ($stage->rounds as $round) {
                    $windowOf[$stage->estimate->stageId.'#'.$round->estimate->shape->key] = [$round->projectedStartsAt, $round->projectedEndsAt];
                }
            }
        }

        $windows = [];

        foreach ($lens as $person) {
            foreach ($person->openMatches as $match) {
                $window = $windowOf[$match->stageId.'#'.$match->roundKey] ?? null;

                if ($window !== null) {
                    $windows[$person->userId][] = $window;
                }
            }
        }

        return $windows;
    }

    /**
     * @param  list<StageInputs>  $stages
     * @param  array<string, list<string>>  $rosterOf  entrant ULID => user ULIDs
     * @param  list<string>  $activeEntrants
     * @param  array<string, list<string>>  $busyIn
     * @param  array<string, int>  $verified  stage ULID => verified score entries
     */
    private function row(
        Competition $competition,
        array $stages,
        TimelineResult $timeline,
        string $disciplineName,
        ?CarbonImmutable $eventEnd,
        CarbonImmutable $now,
        bool $pauseActive,
        array $rosterOf,
        array $activeEntrants,
        array $busyIn,
        array $verified,
    ): BoardRowData {
        $blocks = [];
        $reserves = 0;
        $stalled = false;
        $activeRosters = array_map(static fn (string $entrantId): array => $rosterOf[$entrantId] ?? [], $activeEntrants);

        foreach ($timeline->stages as $index => $projection) {
            $input = $stages[$index];
            $work = WorkDone::of($projection->estimate, $input->facts);
            $dispersion = Dispersion::of($projection->estimate, $input->facts);
            $status = StageStatusResolver::of($projection, $input->facts, $pauseActive, $now);
            $openRosters = [];
            $openSessionFailed = [];

            foreach ($input->facts as $fact) {
                if ($fact->isOpen() && ! $fact->isBye && count($fact->entrantIds) === 2) {
                    $openRosters[] = array_merge(...array_map(static fn (string $id): array => $rosterOf[$id] ?? [], $fact->entrantIds));
                    $openSessionFailed[] = Blocking::sessionFailed($fact->sessionState);
                }
            }

            $blocking = Blocking::of((string) $competition->getKey(), $openRosters, $activeRosters, $busyIn, $openSessionFailed);
            $reserves += $projection->remainingReserveMinutes();
            $stalled = $stalled || $status === BlockStatus::Stalled;
            $leaderboard = $input->stage->isLeaderboard();

            $blocks[] = new BoardBlockData(
                stageId: $input->stage->id,
                name: $input->stage->name,
                format: $input->stage->format,
                sequence: $input->stage->sequence,
                isLeaderboard: $leaderboard,
                plannedStartsAt: $projection->estimate->plannedStartsAt->toIso8601String(),
                plannedEndsAt: $projection->estimate->plannedEndsAt->toIso8601String(),
                projectedStartsAt: $projection->projectedStartsAt->toIso8601String(),
                projectedEndsAt: $projection->projectedEndsAt->toIso8601String(),
                driftMinutes: $projection->driftMinutes(),
                mapsPlayed: $work['played'],
                mapsExpected: $work['expected'],
                workDone: $work['share'],
                dispersion: $dispersion['value'],
                dispersionLeft: $dispersion['left'],
                dispersionRight: $dispersion['right'],
                blockingShare: $blocking['share'],
                entrantsElsewhere: $blocking['entrantsElsewhere'],
                status: $status,
                calibration: $projection->calibration,
                entrantCount: $input->entrantCount,
                plan: BoardPlanData::ofInput($input->plan),
                rounds: array_map(static fn ($round): BoardRoundData => BoardRoundData::ofRound($round, $input->facts), $projection->rounds),
                leaderboardVerified: $leaderboard ? ($verified[$input->stage->id] ?? 0) : null,
                leaderboardExpected: $leaderboard ? count($activeEntrants) * max(1, (int) ($input->stage->leaderboardSettings()->heats ?? 1)) : null,
            );
        }

        $deadline = $competition->must_finish_by === null ? $eventEnd : CarbonImmutable::instance($competition->must_finish_by);
        $slack = $deadline !== null && $timeline->projectedEndsAt !== null
            ? Slack::of($deadline, $timeline->projectedEndsAt, $reserves)
            : null;

        $phases = Phases::of(
            $competition->signup_opens_at === null ? null : CarbonImmutable::instance($competition->signup_opens_at),
            $competition->signup_closes_at === null ? null : CarbonImmutable::instance($competition->signup_closes_at),
            $timeline->stages === [] ? null : $timeline->stages[0]->projectedStartsAt,
            $competition->starts_at === null ? null : CarbonImmutable::instance($competition->starts_at),
            $competition->check_in_opens_minutes_before,
            $competition->check_in_mode->requiresCheckIn(),
        );

        return new BoardRowData(
            competitionId: (string) $competition->getKey(),
            name: $competition->name,
            slug: $competition->slug,
            disciplineName: $disciplineName,
            status: $competition->status,
            signupOpensAt: $competition->signup_opens_at?->toIso8601String(),
            signupClosesAt: $competition->signup_closes_at?->toIso8601String(),
            startsAt: $competition->starts_at?->toIso8601String(),
            mustFinishBy: $competition->must_finish_by?->toIso8601String(),
            deadline: $deadline?->toIso8601String(),
            plannedEndsAt: $timeline->plannedEndsAt?->toIso8601String(),
            projectedEndsAt: $timeline->projectedEndsAt?->toIso8601String(),
            slackMinutes: $slack['minutes'] ?? null,
            slackState: $slack['state'] ?? null,
            stalled: $stalled,
            phases: array_map(static fn (array $phase): BoardPhaseData => new BoardPhaseData(
                $phase['kind'], $phase['startsAt']->toIso8601String(), $phase['endsAt']->toIso8601String(),
            ), $phases),
            blocks: $blocks,
        );
    }

    /**
     * Rosters by entrant, each competition's active entrants, and each
     * entrant's team name for the lens's opponent display.
     *
     * @param  Collection<int, Competition>  $competitions
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>, 2: array<string, string>}
     */
    private function rosters(string $brandId, Collection $competitions): array
    {
        $entrants = Entrant::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('competition_id', $competitions->pluck('id'))
            ->get(['id', 'competition_id', 'competition_team_id', 'state']);

        $members = CompetitionTeamMember::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('competition_team_id', $entrants->pluck('competition_team_id')->unique())
            ->get(['competition_team_id', 'user_id'])
            ->groupBy('competition_team_id');

        $teams = CompetitionTeam::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $entrants->pluck('competition_team_id'))
            ->pluck('name', 'id');

        $rosterOf = [];
        $active = [];
        $teamOf = [];

        foreach ($entrants as $entrant) {
            $rosterOf[(string) $entrant->id] = array_values(array_map(strval(...), ($members->get($entrant->competition_team_id) ?? collect())->pluck('user_id')->all()));
            $teamOf[(string) $entrant->id] = (string) ($teams[$entrant->competition_team_id] ?? '—');

            if (in_array($entrant->state, [EntrantState::Registered, EntrantState::CheckedIn], true)) {
                $active[(string) $entrant->competition_id][] = (string) $entrant->id;
            }
        }

        return [$rosterOf, $active, $teamOf];
    }

    /**
     * Every open match with both sides known, across the event, for blocking.
     *
     * @param  array<string, list<StageInputs>>  $inputs
     * @param  array<string, list<string>>  $rosterOf
     * @return list<array{competitionId: string, userIds: list<string>, live: bool, due: bool}>
     */
    private function openMatches(array $inputs, array $rosterOf, CarbonImmutable $now): array
    {
        $open = [];

        foreach ($inputs as $competitionId => $stages) {
            foreach ($stages as $stage) {
                foreach ($stage->facts as $fact) {
                    if (! $fact->isOpen() || $fact->isBye || count($fact->entrantIds) !== 2) {
                        continue;
                    }

                    $open[] = [
                        'competitionId' => (string) $competitionId,
                        'userIds' => array_merge(...array_map(static fn (string $id): array => $rosterOf[$id] ?? [], $fact->entrantIds)),
                        'live' => $fact->state === MatchState::Live,
                        'due' => $fact->scheduledAt !== null && $fact->scheduledAt <= $now,
                    ];
                }
            }
        }

        return $open;
    }

    /**
     * Every open, two-sided match across the event's competitions, paired
     * with its entrant ULIDs, for the participant lens (board design §5.3).
     * `playable` on the resulting `BoardPersonMatchData` needs the
     * competition's projected timeline, so this runs after the row loop has
     * filled `$timelines`.
     *
     * @param  Collection<int, Competition>  $competitions
     * @param  array<string, list<StageInputs>>  $inputs
     * @param  array<string, TimelineResult>  $timelines
     * @return list<array{match: BoardPersonMatchData, sides: list<string>}>
     */
    private function lensMatches(Collection $competitions, array $inputs, array $timelines): array
    {
        $open = [];

        foreach ($competitions as $competition) {
            $id = (string) $competition->getKey();

            foreach ($inputs[$id] ?? [] as $index => $stage) {
                $current = $timelines[$id]->stages[$index]->currentRound()?->estimate->shape->key;

                foreach ($stage->facts as $fact) {
                    if (! $fact->isOpen() || $fact->isBye || count($fact->entrantIds) !== 2) {
                        continue;
                    }

                    [$bracket, $round] = explode('|', $fact->roundKey);

                    $open[] = [
                        'match' => new BoardPersonMatchData(
                            matchId: $fact->matchId,
                            competitionId: $id,
                            competitionName: $competition->name,
                            stageId: $stage->stage->id,
                            roundKey: $fact->roundKey,
                            bracket: $bracket === '' ? null : $bracket,
                            round: (int) $round,
                            opponentName: '—',
                            state: $fact->state,
                            scheduledAt: $fact->scheduledAt?->toIso8601String(),
                            playable: $fact->roundKey === $current,
                        ),
                        'sides' => $fact->entrantIds,
                    ];
                }
            }
        }

        return $open;
    }

    /**
     * @param  array<string, list<StageInputs>>  $inputs
     * @return array<string, int>
     */
    private function verifiedEntries(string $brandId, array $inputs): array
    {
        $leaderboards = [];

        foreach ($inputs as $stages) {
            foreach ($stages as $stage) {
                if ($stage->stage->isLeaderboard()) {
                    $leaderboards[] = $stage->stage->id;
                }
            }
        }

        if ($leaderboards === []) {
            return [];
        }

        return ScoreEntry::withoutBrandScope()
            ->selectRaw('stage_id, count(*) as aggregate')
            ->where('brand_id', $brandId)
            ->whereIn('stage_id', $leaderboards)
            ->whereNotNull('verified_at')
            ->groupBy('stage_id')
            ->pluck('aggregate', 'stage_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * The board's time window: the event's, else what the blocks span, else
     * a day from now (review focus: an event without known times).
     *
     * @param  list<BoardRowData>  $rows
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(?CarbonImmutable $eventStart, ?CarbonImmutable $eventEnd, array $rows, CarbonImmutable $now): array
    {
        $starts = [];
        $ends = [];

        foreach ($rows as $row) {
            foreach ($row->blocks as $block) {
                $starts[] = CarbonImmutable::parse($block->plannedStartsAt);
                $ends[] = CarbonImmutable::parse($block->projectedEndsAt);
            }
        }

        $start = $eventStart ?? ($starts === [] ? $now : min($starts));
        $end = $eventEnd ?? ($ends === [] ? $now->addDay() : max($ends));
        $end = $end > $start ? $end : $start->addDay();

        // A typo'd end year must not ask the demand slicer for millions of
        // boxes; no event the board serves runs longer than this.
        return [$start, min($end, $start->addDays(self::MAX_WINDOW_DAYS))];
    }
}

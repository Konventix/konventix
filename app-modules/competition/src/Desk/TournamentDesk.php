<?php

declare(strict_types=1);

namespace Konventix\Competition\Desk;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Route;
use Konventix\Competition\Actions\Concerns\RefusesOnceAResultIsRecorded;
use Konventix\Competition\Data\CheckInDeskMemberData;
use Konventix\Competition\Data\DeskDisputeData;
use Konventix\Competition\Data\DeskEntrantData;
use Konventix\Competition\Data\DeskMatchData;
use Konventix\Competition\Data\DeskPowersData;
use Konventix\Competition\Data\DeskReportData;
use Konventix\Competition\Data\DeskScoreEntryData;
use Konventix\Competition\Data\DeskServerReportData;
use Konventix\Competition\Data\DeskServerResultData;
use Konventix\Competition\Data\DeskSideData;
use Konventix\Competition\Data\DeskStageData;
use Konventix\Competition\Data\DeskStandingData;
use Konventix\Competition\Data\GrandPrixDetailData;
use Konventix\Competition\Data\TournamentDeskData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchConnection;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchServer;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\PreviousStageField;
use Konventix\Competition\Seeding\SignupField;
use Konventix\Competition\Seeding\StageCompletion;
use Konventix\Competition\Seeding\SwissRounds;
use Konventix\Competition\Standings\GrandPrixAdvancement;
use Konventix\Competition\Support\GameServerMatches;

/**
 * The tournament desk's read side (design §9, D-CMP-21): one competition as
 * the people running it need to see it.
 *
 * **This runs on the operator admin host**, which resolves no brand and
 * hardens `BrandScope` to zero rows (ADR-0029). Every query escapes the scope
 * and names the competition's own brand — never ambient context, and never a
 * relation, which would re-apply the scope on the related model
 * (.ai/rules/app-modules-src.md). The whole field's names, slots, reports and
 * standings are read in one query each rather than per match: a desk on a
 * sixty-four team bracket must not be sixty-four round trips.
 *
 * The seed list is `SignupField`'s — the same definition `GenerateBracket`
 * draws from — so the order the desk sees is the order the bracket gets.
 *
 * What the viewer may do comes in as `DeskPowers` (ADR-0015 step 4, R25); the
 * desk itself asks no gate.
 */
final class TournamentDesk
{
    use RefusesOnceAResultIsRecorded;

    /**
     * The desk badge for a match GameOps should be running but has reported
     * nothing on (C4, #787): see `awaitsServer()`. Computed for the desk,
     * never stored in `competition_match_servers.session_state`.
     */
    public const string NO_SERVER = 'no_server';

    /**
     * Minutes past a match's time before the desk says "No server yet": a
     * healthy server is live by then (the lead time is ten minutes). GameOps'
     * own overdue gauge waits as long (`game-ops.overdue_grace_minutes`).
     */
    public const int NO_SERVER_GRACE_MINUTES = 5;

    public function __construct(
        private readonly SignupField $signupField,
        private readonly PreviousStageField $previousStageField,
        private readonly StageCompletion $completion,
        private readonly SwissRounds $swissRounds,
    ) {}

    public function for(Competition $competition, ?string $stageId = null, ?DeskPowers $powers = null, ?string $matchId = null): TournamentDeskData
    {
        $powers ??= DeskPowers::none();

        // #818: GameOps' session page links here with its match; the desk opens that match's stage.
        $stage = $this->stageOf($competition, $stageId ?? $this->stageOfMatch($competition, $matchId));

        /** @var Collection<int, Entrant> $entrants */
        $entrants = Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->get()
            ->keyBy('id');

        $teams = CompetitionTeam::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('id', $entrants->pluck('competition_team_id')->unique())
            ->get()
            ->keyBy('id');
        $teamNames = $teams->map(static fn (CompetitionTeam $team): string => $team->name);

        // #819: each side's roster for "Show seats", with the names the check-in desk shows.
        /** @var array<string, list<string>> $rosters entrant id => user ids */
        $rosters = [];

        foreach ($entrants as $entrant) {
            $rosters[(string) $entrant->getKey()] = $teams->get($entrant->competition_team_id)?->memberUserIds() ?? [];
        }

        $memberNames = ParticipantProfile::displayNamesFor(array_values(array_unique(array_merge([], ...array_values($rosters)))));
        $membersOf = static fn (?string $entrantId): array => $entrantId === null ? [] : array_map(
            static fn (string $userId): CheckInDeskMemberData => new CheckInDeskMemberData(userId: $userId, displayName: $memberNames[$userId] ?? '—', atTheDoor: false),
            $rosters[$entrantId] ?? [],
        );

        $nameOf = fn (?string $entrantId): string => $entrantId === null
            ? '—'
            : (string) ($teamNames[$entrants->get($entrantId)->competition_team_id ?? ''] ?? '—');

        $matches = $stage === null ? new Collection : CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('stage_id', $stage->id)
            // Double elimination's three brackets in the order they are
            // played; a group stage's `group-a`, `group-b`… and the one-bracket
            // formats' null fall through to the name.
            ->orderByRaw("CASE bracket WHEN 'winners' THEN 1 WHEN 'losers' THEN 2 WHEN 'grand_final' THEN 3 ELSE 0 END")
            ->orderBy('bracket')
            ->orderBy('round')
            ->orderBy('position')
            ->get();

        $slots = MatchSlot::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_match_id', $matches->pluck('id'))
            ->orderBy('position')
            ->get()
            ->groupBy('competition_match_id');

        // Empty slots still fed by an undecided match, as `match|slot`: the
        // same rule `SettlesAMatch::guardEverySideHasArrived()` refuses on.
        $unfinished = $matches->where('state', '!=', MatchState::Finished)->pluck('id')->all();
        $awaited = MatchConnection::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('source_match_id', $unfinished)
            ->get(['target_match_id', 'target_slot'])
            ->map(fn (MatchConnection $edge): string => $edge->target_match_id.'|'.$edge->target_slot)
            ->flip();

        // GameOps' badge (board design §8.4 point 3) and, for the desk, the
        // join password: one read for the whole stage, keyed by match.
        $servers = MatchServer::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('match_id', $matches->pluck('id'))
            ->get(['match_id', 'session_state', 'server_password'])
            ->keyBy('match_id');
        // A typed lookup, not `$servers->get()?->…`: Larastan types
        // `Collection::get()` as never-null and reports the nullsafe.
        $serverOf = static fn (string $matchId): ?MatchServer => $servers->get($matchId);
        // "No server yet" (C4, RUN-04, RUN-08) and the badge's way to the
        // GameOps session (RUN-17): GameOps' session list, which opens the
        // match's session itself. By route name behind `Route::has()`, so
        // this module imports nothing of GameOps.
        $runsServers = GameServerMatches::runOnServers($competition);
        $noServerBy = now()->subMinutes(self::NO_SERVER_GRACE_MINUTES);
        $hasSessionList = Route::has('admin.game-ops.sessions.index');
        $sessionLink = static fn (string $matchId): ?string => $hasSessionList
            ? route('admin.game-ops.sessions.index', ['match' => $matchId], absolute: false)
            : null;
        // Asked once per desk build, not per row: the join password is the
        // desk's to see, not every console reader's.
        $mayRecordResults = $powers->recordResults;
        $mayCorrectResults = $powers->correctResults;
        // The two capabilities the desk's proof route accepts (#322): a link
        // is offered only to an account that route would answer.
        $mayOpenProofs = $mayRecordResults || $mayCorrectResults;

        return new TournamentDeskData(
            competitionId: (string) $competition->getKey(),
            name: $competition->name,
            status: $competition->status,
            startsAt: $competition->starts_at?->toIso8601String(),
            checkInMode: $competition->check_in_mode,
            resultSubmissionMode: $competition->result_submission_mode,
            checkedIn: $entrants->where('state', EntrantState::CheckedIn)->count(),
            stage: $stage === null ? null : $this->stageData($stage),
            field: $stage === null ? [] : array_map(
                function (string $entrantId) use ($entrants, $nameOf): DeskEntrantData {
                    /** @var Entrant $entrant */
                    $entrant = $entrants->get($entrantId);

                    return new DeskEntrantData(
                        id: $entrantId,
                        teamName: $nameOf($entrantId),
                        seed: $entrant->seed,
                        state: $entrant->state,
                    );
                },
                $this->fieldOf($stage),
            ),
            matches: $matches->map(static function (CompetitionMatch $match) use ($serverOf, $mayRecordResults, $slots, $nameOf, $awaited, $runsServers, $noServerBy, $sessionLink, $membersOf): DeskMatchData {
                $server = $serverOf($match->id);
                $sessionState = $server?->session_state;

                if ($sessionState === null && $runsServers && self::awaitsServer($match, $noServerBy)) {
                    $sessionState = self::NO_SERVER;
                }

                return new DeskMatchData(
                    id: $match->id,
                    bracket: $match->bracket,
                    round: $match->round,
                    position: $match->position,
                    state: $match->state,
                    scheduledAt: $match->scheduled_at?->toIso8601String(),
                    disputed: $match->isDisputed(),
                    startedAt: $match->started_at?->toIso8601String(),
                    sessionState: $sessionState,
                    sessionUrl: $sessionState !== null && $sessionState !== 'live' ? $sessionLink($match->id) : null,
                    serverPassword: $mayRecordResults ? $server?->server_password : null,
                    runsOnServer: $runsServers,
                    gameOpsUrl: $runsServers ? $sessionLink($match->id) : null,
                    sides: array_values(($slots->get($match->id) ?? new Collection)->map(
                        fn (MatchSlot $slot): DeskSideData => new DeskSideData(
                            position: $slot->position,
                            entrantId: $slot->entrant_id,
                            teamName: $slot->entrant_id === null ? null : $nameOf($slot->entrant_id),
                            score: $slot->score,
                            winner: $slot->entrant_id !== null && $slot->entrant_id === $match->winner_entrant_id,
                            awaiting: $slot->entrant_id === null && $awaited->has($match->id.'|'.$slot->position),
                            members: $membersOf($slot->entrant_id),
                        ),
                    )->all()),
                );
            })->values()->all(),
            disputes: $this->disputes($competition, $matches->filter->isDisputed(), $nameOf, $mayOpenProofs),
            standings: $stage === null ? [] : $this->standings($stage, $nameOf),
            queue: $stage === null || ! $stage->isLeaderboard() ? [] : $this->queue($stage, $nameOf, $mayOpenProofs),
            powers: new DeskPowersData(
                checkInEntrants: $powers->checkInEntrants,
                recordResults: $mayRecordResults,
                correctResults: $mayCorrectResults,
                manageSchedule: $powers->manageSchedule,
                chatInbox: $powers->opensChatInbox(),
            ),
            stages: Stage::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->orderBy('sequence')
                ->get()
                ->map(fn (Stage $each): DeskStageData => $this->stageData($each))
                ->all(),
            serverResults: $this->serverResults($competition, $nameOf),
        );
    }

    /**
     * A match GameOps was told about (`announced_at`, both sides known) that
     * is still only scheduled, `NO_SERVER_GRACE_MINUTES` past its time, and
     * on which GameOps has reported nothing yet (the caller checks the
     * session state is empty): its session is waiting, provisioning or
     * configuring, or the desk abandoned it. Never a failure, never live.
     */
    private static function awaitsServer(CompetitionMatch $match, CarbonInterface $noServerBy): bool
    {
        return $match->state === MatchState::Scheduled
            && $match->announced_at !== null
            && $match->scheduled_at !== null
            && $match->scheduled_at->lessThanOrEqualTo($noServerBy);
    }

    /**
     * The stage the desk shows: the one the switcher asked for, or the
     * field's first stage in sequence order (§7.3, board design §9.3).
     */
    /** The stage a match of this competition belongs to; null for any other id. */
    private function stageOfMatch(Competition $competition, ?string $matchId): ?string
    {
        if ($matchId === null) {
            return null;
        }

        /** @var string|null */
        return CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->whereKey($matchId)
            ->value('stage_id');
    }

    private function stageOf(Competition $competition, ?string $stageId): ?Stage
    {
        $stages = Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->orderBy('sequence');

        /** @var Stage|null */
        return ($stageId === null ? null : (clone $stages)->whereKey($stageId)->first()) ?? $stages->first();
    }

    private function stageData(Stage $stage): DeskStageData
    {
        $settings = $stage->isLeaderboard() ? $stage->leaderboardSettings() : null;

        return new DeskStageData(
            id: $stage->id,
            name: $stage->name,
            format: $stage->format,
            isLeaderboard: $stage->isLeaderboard(),
            generated: $stage->isGenerated(),
            hasResult: $this->hasRecordedResult($stage),
            heats: $settings?->heats,
            unit: $settings?->unit,
            sequence: $stage->sequence,
            entrySource: $stage->entry_source->value,
            closed: $stage->closed_at !== null,
            done: $this->completion->isDone($stage),
            grandPrix: GrandPrixDetailData::ofStage($stage),
            swiss: $stage->format === StageFormat::Swiss->value ? $this->swissRounds->progress($stage) : null,
        );
    }

    /**
     * The field a stage is drawn from: signup for the first, the previous
     * stage's standings (once it is done) for a later one, and the drawn
     * field once a later stage is drawn.
     *
     * @return list<string>
     */
    private function fieldOf(Stage $stage): array
    {
        if ($stage->entry_source !== StageEntrySource::PreviousStage) {
            return $this->signupField->entrantIds($stage);
        }

        if ($stage->isGenerated()) {
            return array_map(strval(...), $stage->drawn_entrant_ids ?? []);
        }

        $previous = $this->completion->previousOf($stage);

        return $previous !== null && $this->completion->isDone($previous)
            ? $this->previousStageField->entrantIds($stage)
            : [];
    }

    /**
     * Every open dispute with both claims and the reason it was raised
     * (§8.4). The reason is the latest `disputed` history row's note — the
     * dispute Action writes it nowhere else.
     *
     * @param  Collection<int, CompetitionMatch>  $disputed
     * @param  callable(?string): string  $nameOf
     * @return list<DeskDisputeData>
     */
    private function disputes(Competition $competition, Collection $disputed, callable $nameOf, bool $mayOpenProofs): array
    {
        if ($disputed->isEmpty()) {
            return [];
        }

        $ids = $disputed->pluck('id');

        $reports = MatchResultReport::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_match_id', $ids)
            // The sides' claims only: a game-server report has no entrant and
            // is shown in the desk's own queue, never as a side's claim (spec A8).
            ->where('source', ReportSource::Participant->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('competition_match_id');

        // The game server's result, as evidence beside the claims (spec A8):
        // the latest one, a superseded report included (#429). The winner it named is on its `server_result_pending`
        // entry; the report itself keeps only the score line.
        $serverReports = MatchResultReport::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_match_id', $ids)
            ->where('source', ReportSource::GameServer->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->keyBy('competition_match_id');

        $serverWinners = MatchHistoryEntry::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_match_id', $serverReports->keys())
            ->where('kind', MatchHistoryKind::ServerResultPending->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->keyBy('competition_match_id')
            ->map(fn (MatchHistoryEntry $entry): ?string => $entry->payloadData()->winnerEntrantId);

        $reasons = MatchHistoryEntry::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_match_id', $ids)
            ->where('kind', MatchHistoryKind::Disputed->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->keyBy('competition_match_id');

        return array_values($disputed->map(fn (CompetitionMatch $match): DeskDisputeData => new DeskDisputeData(
            matchId: $match->id,
            bracket: $match->bracket,
            round: $match->round,
            position: $match->position,
            disputedAt: $match->disputed_at?->toIso8601String() ?? '',
            reason: $reasons->get($match->id)?->payloadData()->note,
            recorded: $match->state === MatchState::Finished,
            reports: array_values(($reports->get($match->id) ?? new Collection)->map(
                fn (MatchResultReport $report): DeskReportData => new DeskReportData(
                    entrantId: $report->entrant_id,
                    teamName: $nameOf($report->entrant_id),
                    scores: $report->normalisedScores(),
                    proofUrl: $mayOpenProofs ? $this->proofUrl($competition->id, $report->proof_media_id) : null,
                    reportedAt: $report->updated_at?->toIso8601String() ?? '',
                ),
            )->all()),
            serverReport: $this->serverReportEvidence($serverReports->get($match->id), $serverWinners->get($match->id)),
        ))->all());
    }

    private function serverReportEvidence(?MatchResultReport $report, ?string $winnerEntrantId): ?DeskServerReportData
    {
        if ($report === null) {
            return null;
        }

        return new DeskServerReportData(
            scores: $report->normalisedScores(),
            winnerEntrantId: $report->winner_entrant_id ?? $winnerEntrantId,
            reportedAt: $report->created_at?->toIso8601String() ?? '',
        );
    }

    /**
     * Game-server results the desk has to decide (spec A8): escalated ones
     * (`desk_confirm` at once, `sides_confirm` after the window), oldest
     * first, across every stage of the competition — not only the one on
     * screen (#429). Only those of a match still open (scheduled or live): a
     * `desk_confirm` report is filed escalated, so the tick never drops it
     * when its match is cancelled, and a dead match has nothing left to
     * confirm. Each row carries its stage, its sides' names and the winner
     * the server named, so the queue reads without the on-screen stage's
     * matches.
     *
     * @param  callable(?string): string  $nameOf
     * @return list<DeskServerResultData>
     */
    private function serverResults(Competition $competition, callable $nameOf): array
    {
        $reports = MatchResultReport::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_match_id', CompetitionMatch::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->whereIn('state', [MatchState::Scheduled->value, MatchState::Live->value])
                ->select('id'))
            ->where('source', ReportSource::GameServer->value)
            ->whereNull('superseded_at')
            ->whereNotNull('escalated_at')
            ->orderBy('escalated_at')
            ->orderBy('id')
            ->get();

        if ($reports->isEmpty()) {
            return [];
        }

        $matches = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('id', $reports->pluck('competition_match_id'))
            ->get()
            ->keyBy('id');

        $slots = MatchSlot::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_match_id', $matches->keys())
            ->orderBy('position')
            ->get()
            ->groupBy('competition_match_id');

        $stageNames = Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('id', $matches->pluck('stage_id')->filter()->unique())
            ->pluck('name', 'id');

        return array_values($reports
            ->map(function (MatchResultReport $report) use ($matches, $slots, $stageNames, $nameOf): DeskServerResultData {
                /** @var CompetitionMatch $match */
                $match = $matches->get($report->competition_match_id);
                $sides = [];

                foreach ($slots->get($match->id) ?? new Collection as $slot) {
                    $sides[] = $slot->entrant_id === null ? '—' : $nameOf($slot->entrant_id);
                }

                return new DeskServerResultData(
                    matchId: $match->id,
                    reportId: $report->id,
                    bracket: $match->bracket,
                    round: $match->round,
                    position: $match->position,
                    scores: $report->normalisedScores(),
                    reportedAt: $report->created_at?->toIso8601String() ?? '',
                    escalatedAt: $report->escalated_at?->toIso8601String() ?? '',
                    stageName: $match->stage_id === null ? null : ($stageNames[$match->stage_id] ?? null),
                    sides: $sides,
                    disputed: $match->isDisputed(),
                    winnerName: $report->winner_entrant_id === null ? null : $nameOf($report->winner_entrant_id),
                );
            })
            ->all());
    }

    /**
     * @param  callable(?string): string  $nameOf
     * @return list<DeskStandingData>
     */
    private function standings(Stage $stage, callable $nameOf): array
    {
        $rows = Standing::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->orderBy('group')
            ->orderByRaw('placement IS NULL')
            ->orderBy('placement')
            ->get();

        $marks = GrandPrixAdvancement::marksFor($stage, $rows);
        $entryRounds = $stage->entry_rounds ?? [];

        return array_values($rows
            ->map(fn (Standing $row): DeskStandingData => new DeskStandingData(
                entrantId: $row->entrant_id,
                teamName: $nameOf($row->entrant_id),
                group: $row->group,
                placement: $row->placement,
                wins: $row->wins,
                losses: $row->losses,
                draws: $row->draws,
                points: $row->points,
                tiebreaker: $row->tiebreaker,
                advance: $marks[$row->entrant_id] ?? null,
                score: $row->score,
                joinedRound: isset($entryRounds[$row->entrant_id]) ? (int) $entryRounds[$row->entrant_id] : null,
            ))
            ->all());
    }

    /**
     * The verification queue (§8.3): entries nobody has verified or turned
     * down yet, oldest first — the one that has waited longest is looked at
     * first.
     *
     * @param  callable(?string): string  $nameOf
     * @return list<DeskScoreEntryData>
     */
    private function queue(Stage $stage, callable $nameOf, bool $mayOpenProofs): array
    {
        return array_values(ScoreEntry::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->whereNull('verified_at')
            ->whereNull('rejected_at')
            ->orderBy('updated_at')
            ->orderBy('id')
            ->get()
            ->map(fn (ScoreEntry $entry): DeskScoreEntryData => new DeskScoreEntryData(
                id: $entry->id,
                entrantId: $entry->entrant_id,
                teamName: $nameOf($entry->entrant_id),
                heat: $entry->heat,
                value: (float) $entry->value,
                note: $entry->note,
                proofUrl: $mayOpenProofs ? $this->proofUrl($stage->competition_id, $entry->proof_media_id) : null,
                submittedAt: $entry->updated_at?->toIso8601String() ?? '',
            ))
            ->all());
    }

    /**
     * Where the desk can look at a proof: Competition's own desk route, which
     * checks the capability and that the media is this competition's proof
     * (#322). Path-only, so it resolves on whichever console host the desk is
     * open on. Viewing only — the desk offers no upload.
     */
    private function proofUrl(string $competitionId, ?string $mediaId): ?string
    {
        return $mediaId === null
            ? null
            : route('admin.competitions.proofs.show', ['competition' => $competitionId, 'media' => $mediaId], false);
    }
}

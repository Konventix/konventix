<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Collection;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\CallToPlay;
use Konventix\Competition\Actions\CancelCompetition;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\CloseLeaderboardStage;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\RejectScoreEntry;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Actions\SeedStage;
use Konventix\Competition\Actions\StartCompetition;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Actions\VerifyScoreEntry;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\LeaderboardAggregate;
use Konventix\Competition\Enums\LeaderboardDirection;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchConnection;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Seeding\ManualSeedSource;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The event days of the tournaments (STORY.md "Demo-LAN Live",
 * "Rückblick", "Archiv", "Turniertag"): signups closed, teams checked in,
 * brackets seeded and drawn, matches timed and played, and — on the past
 * editions — every competition played to the end and finished, so its
 * standings stand next to its prizes.
 *
 * A match is played the way players play it: both captains report the same
 * score (`ReportMatchResult`), which records it, advances the bracket and
 * recomputes the standings (`SettlesAMatch`). The desk acts only where the
 * desk does — signup close, check-in, seeding, draw, start, timing, the
 * call to play, confirming lap times, finishing — as the system actor, and
 * where an Action names the person at the desk, that is the volunteer
 * member ({@see ShowcasePlayers::DESK_MEMBER}).
 *
 * The live edition stops mid-play on purpose:
 *
 * - **CS2 5on5 Cup**: the two quarter-finals of one half were played
 *   yesterday evening and their semi-final is timed for tomorrow 11:00 (its
 *   GameOps session waits); in the other half, Team David's quarter-final
 *   was played after its server failed to configure, the opponent has
 *   reported and David's report is missing, and the other one is running
 *   live on a static server. Semi-final two and the final are timed, their
 *   sides still to come.
 * - **Rocket League 2on2**: group stage, rounds one and two played, round
 *   three called to play; in group A one match is disputed (the two reports
 *   differ) and one is settled, group B's round three is still ahead. A
 *   playoff stage takes the best four once the groups are done.
 * - **Zeitrennen**: seven times confirmed, two waiting for the desk (one of
 *   them over half an hour), one player without a time.
 * - **Mario Kart Grand-Prix-Meisterschaft**: a four-heat leaderboard
 *   qualifier (twelve go on to a final stage), cups one to three verified
 *   for all 24, cup four half-way (verified, waiting, turned down, missing),
 *   a tie for places 12 and 13. The qualifier stays open (#646).
 * - Two night pauses on the board ("slow", as nights at a LAN are).
 *
 * Times are wall clocks of the event (Europe/Berlin, ADR-0027) on its days;
 * on the live edition what happened "today" is placed relative to the real
 * now. Every write runs under the moment it happened at.
 */
final class ShowcasePlay
{
    private ShowcaseContext $context;

    private ShowcaseEvent $event;

    /** @var list<float> lap times in seconds, the order the players drive */
    private const array LAP_TIMES = [61.284, 59.912, 63.007, 58.731, 60.455, 62.118, 64.902, 59.377, 65.240, 60.019];

    /** How many people drive the live grand-prix championship. */
    public const int MARIO_KART_FIELD = 24;

    /**
     * The grand-prix totals of the live championship, one row per driver in
     * the order they entered, one value per cup (4 races x at most 15 points).
     * Rows of three are drivers without a fourth cup: 4 (rows 14 to 17) are
     * waiting for the desk, row 18 was turned down (see {@see self::MARIO_KART_PENDING}),
     * the last five have not driven it yet. The sums are chosen so that the
     * table ranks 12 and 13 on the same 147 (a tie at the cut-off).
     *
     * @var list<list<int>>
     */
    private const array MARIO_KART_CUPS = [
        [50, 42, 47, 42], [48, 52, 47, 54], [39, 34, 41, 33], [39, 46, 39, 44], [52, 45, 49, 44], [38, 43, 38, 44],
        [47, 41, 48, 41], [36, 42, 35, 40], [41, 34, 39, 33], [44, 49, 43, 50], [37, 32, 38, 31], [46, 53, 46, 50],
        [47, 40, 45, 40], [31, 35, 30, 37], [51, 56, 51], [51, 46, 45], [41, 39, 44], [38, 43, 39], [46, 42, 41],
        [38, 36, 41], [35, 39, 35], [38, 33, 32], [31, 30, 35], [28, 32, 28],
    ];

    /** The fourth cup of the drivers 14 to 18, entered but not counted (yet). */
    private const array MARIO_KART_PENDING = [14 => 40, 15 => 38, 16 => 45, 17 => 35, 18 => 58];

    public function __construct(private readonly ShowcaseGameSessions $sessions) {}

    public function live(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $this->context = $context;
        $this->event = $event;

        match ($event->stage) {
            ShowcaseStage::Archived => $this->archived(),
            ShowcaseStage::Concluded => $this->concluded(),
            ShowcaseStage::Live => $this->liveEdition(),
            ShowcaseStage::Cancelled => $this->cancelled(),
            default => null,
        };
    }

    private function archived(): void
    {
        $rocketLeague = $this->competition(ShowcaseCompetitions::ROCKET_LEAGUE_SLUG);

        if ($rocketLeague === null || ! $this->hasField($rocketLeague)) {
            return;
        }

        $stage = $this->start($rocketLeague, $this->wall(0, 11, 30));
        $this->playOut($stage, [$this->wall(0, 13, 0), $this->wall(1, 15, 0)], 3);
        $this->finish($rocketLeague, $this->wall(1, 16, 0));
    }

    private function concluded(): void
    {
        $cup = $this->competition(ShowcaseCompetitions::CS2_CUP_SLUG);

        if ($cup !== null && $this->hasField($cup)) {
            $stage = $this->start($cup, $this->wall(0, 13, 0));
            $this->playOut($stage, [$this->wall(0, 15, 0), $this->wall(1, 14, 0), $this->wall(2, 13, 0)], 13);
            $this->finish($cup, $this->wall(2, 14, 30));
        }

        $timeTrial = $this->competition(ShowcaseCompetitions::TIME_TRIAL_SLUG);

        if ($timeTrial !== null && $this->hasField($timeTrial)) {
            $stage = $this->start($timeTrial, $this->wall(0, 13, 0));

            foreach ($this->field($timeTrial) as $index => $entrant) {
                $submitted = $this->wall(0, 15, 0)->addMinutes(30 * $index);
                $entry = $this->submit($stage, $entrant, self::LAP_TIMES[$index % count(self::LAP_TIMES)], $submitted);
                $this->verify($entry, $submitted->addMinutes(10));
            }

            $this->at($this->wall(2, 12, 0), fn () => $this->competitionActions()->dispatch(CloseLeaderboardStage::class, $stage->refresh()));
            $this->finish($timeTrial, $this->wall(2, 12, 5));
        }
    }

    private function liveEdition(): void
    {
        $this->pauses();
        $this->liveCup();
        $this->liveRocketLeague();
        $this->liveTimeTrial();
        $this->liveMarioKart();
    }

    /**
     * The tournament day was called off (STORY.md "its competition
     * cancelled"): the desk cancels the cup before the event itself is
     * cancelled in `Close`, so the entries' ticket locks are released with
     * it and nobody loses a ticket under a running entry.
     */
    private function cancelled(): void
    {
        $cup = $this->competition(ShowcaseCompetitions::CS2_CUP_SLUG);

        if ($cup !== null) {
            $this->competitionActions()->dispatch(CancelCompetition::class, $cup);
        }
    }

    private function liveCup(): void
    {
        $cup = $this->competition(ShowcaseCompetitions::CS2_CUP_SLUG);

        if ($cup === null) {
            return;
        }

        if (count($this->field($cup)) !== 8) {
            $this->context->note('competition: the live CS2 bracket skipped, it is drawn for a field of eight complete teams');

            return;
        }

        $now = CarbonImmutable::now();
        $stage = $this->start($cup, $this->wall(0, 15, 0));
        $quarters = $this->matches($stage, 1);
        $davids = $this->entrantNamed($cup, ShowcaseEntries::TEAM_DAVID);

        $davidsMatch = $quarters->first(fn (CompetitionMatch $match): bool => $davids !== null && in_array((string) $davids->getKey(), $this->sides($match), true))
            ?? $quarters->first();

        if ($davidsMatch === null) {
            return;
        }

        $davidsSemi = $this->targetOf($davidsMatch);
        $sibling = $quarters->first(fn (CompetitionMatch $match): bool => ! $match->is($davidsMatch) && $this->targetOf($match)?->is($davidsSemi) === true);
        $otherHalf = $quarters->reject(fn (CompetitionMatch $match): bool => $match->is($davidsMatch) || ($sibling !== null && $match->is($sibling)))->values();

        // Yesterday evening: one half of the bracket played out.
        foreach ($otherHalf as $index => $match) {
            $this->play($match, $this->wall(0, 18 + $index, 0), upset: $index === 1, winnerScore: 13);
        }

        // Its semi-final is timed for tomorrow, past the lead window: the
        // GameOps session waits.
        $otherSemi = $otherHalf->isEmpty() ? null : $this->targetOf($otherHalf->first());

        if ($otherSemi !== null) {
            $this->schedule($otherSemi, $this->wall(2, 11, 0), $now->subMinutes(5));
        }

        // Team David's quarter-final: the desk put it on a catalogue server
        // that could not be configured (no TMT2), they played it anyway, the
        // other side has reported — David's report is what is missing.
        $this->schedule($davidsMatch, $now->subMinutes(90), $this->wall(0, 16, 0));
        $this->at($now->subMinutes(100), fn () => $this->sessions->failOnServer($this->context, $davidsMatch->refresh(), ShowcaseGameCatalogue::FAILED_SERVER));
        $this->reportOnly($davidsMatch, $davids === null ? null : (string) $davids->getKey(), $now->subMinutes(8), 13, 11);

        // The other quarter-final of David's half runs live on a static
        // server: timed for an hour ago, running late, live since now.
        if ($sibling !== null) {
            $this->schedule($sibling, $now->subMinutes(65), $this->wall(0, 16, 0));
            $this->sessions->liveOnServer($this->context, $sibling->refresh(), ShowcaseGameCatalogue::LIVE_SERVER);
        }

        if ($davidsSemi !== null) {
            $this->schedule($davidsSemi, $this->wall(2, 13, 0), $now->subMinutes(5));

            $final = $this->targetOf($davidsSemi);

            if ($final !== null) {
                $this->schedule($final, $this->wall(2, 16, 0), $now->subMinutes(5));
            }
        }
    }

    private function liveRocketLeague(): void
    {
        $rocketLeague = $this->competition(ShowcaseCompetitions::ROCKET_LEAGUE_SLUG);

        if ($rocketLeague === null) {
            return;
        }

        if (count($this->field($rocketLeague)) !== 8) {
            $this->context->note('competition: the live Rocket League groups skipped, they are drawn for eight teams');

            return;
        }

        $now = CarbonImmutable::now();
        $stage = $this->start($rocketLeague, $this->wall(0, 13, 0));

        $this->at($this->wall(0, 13, 35), fn () => $this->competitionActions()->dispatch(AddStage::class, $rocketLeague->refresh(), new StageData(
            name: 'Playoffs',
            format: StageFormat::SingleElimination->value,
            entrySource: StageEntrySource::PreviousStage,
            advanceCount: 4,
            settings: ['best_of' => 1],
        )));

        foreach ([1, 2] as $round) {
            foreach ($this->matches($stage, $round)->values() as $index => $match) {
                $this->play($match, $this->wall(0, 12 + 2 * $round, 0)->addMinutes(20 * intdiv($index, 2)), upset: $index % 3 === 1, winnerScore: 3);
            }
        }

        $third = $this->matches($stage, 3)->values();
        $groupA = $third->filter(fn (CompetitionMatch $match): bool => $match->bracket === 'group-A')->values();
        $groupB = $third->reject(fn (CompetitionMatch $match): bool => $match->bracket === 'group-A')->values();

        foreach ($groupA as $match) {
            $this->schedule($match, $now->subHours(2), $now->subHours(2)->subMinutes(30));
        }

        foreach ($groupB as $match) {
            $this->schedule($match, $now->addMinutes(30), $now->subHours(2)->subMinutes(30));
        }

        $desk = $this->deskId();
        $this->at($now->subHours(2)->subMinutes(10), fn () => $this->competitionActions()->dispatch(CallToPlay::class, $stage->refresh(), 'group|3', $desk));

        // Group A, round three: one settled, one the two sides remember
        // differently — a dispute for the desk.
        if ($groupA->count() === 2) {
            $this->disputed($groupA[0], $now->subMinutes(95));
            $this->reportBoth($groupA[1], 3, 1, $now->subMinutes(95));
        }
    }

    private function liveTimeTrial(): void
    {
        $timeTrial = $this->competition(ShowcaseCompetitions::TIME_TRIAL_SLUG);

        if ($timeTrial === null || ! $this->hasField($timeTrial)) {
            return;
        }

        $now = CarbonImmutable::now();
        $stage = $this->start($timeTrial, $this->wall(0, 12, 0));
        $field = $this->field($timeTrial);
        $last = count($field) - 1;

        foreach ($field as $index => $entrant) {
            if ($index === $last && $last >= 3) {
                break; // signed up, no time yet
            }

            $waiting = $index >= $last - 2 && $last >= 3;
            $submitted = $waiting
                ? $now->subMinutes($index === $last - 2 ? 50 : 35)
                : $this->wall(0, 13, 0)->addMinutes(45 * $index);
            $entry = $this->submit($stage, $entrant, self::LAP_TIMES[$index % count(self::LAP_TIMES)], $submitted);

            if (! $waiting) {
                $this->verify($entry, $submitted->addMinutes(10));
            }
        }
    }

    /**
     * The grand-prix championship, mid-qualifier (#646): signups closed, the
     * drivers checked in, the final added behind the qualifier (twelve go on).
     * Cups one to three are in and verified for everybody; cup four is
     * half-way: some verified, four waiting in the desk's inbox, one turned
     * down, five still to come. The qualifier stays open so the desk can
     * close it and move the best twelve on by hand.
     */
    private function liveMarioKart(): void
    {
        $championship = $this->competition(ShowcaseCompetitions::MARIO_KART_SLUG);

        if ($championship === null || ! $this->hasField($championship)) {
            return;
        }

        $now = CarbonImmutable::now();
        $stage = $this->start($championship, $this->wall(0, 13, 0));

        $this->at($this->wall(0, 13, 5), fn () => $this->competitionActions()->dispatch(AddStage::class, $championship->refresh(), new StageData(
            name: 'Finale',
            format: StageFormat::Leaderboard->value,
            entrySource: StageEntrySource::PreviousStage,
            advanceCount: 12,
            settings: (new LeaderboardSettings(
                direction: LeaderboardDirection::Higher,
                aggregate: LeaderboardAggregate::Sum,
                heats: 1,
                unit: 'Punkte',
                decimals: 0,
            ))->toStageSettings(),
        )));

        foreach ($this->field($championship) as $index => $entrant) {
            $cups = self::MARIO_KART_CUPS[$index] ?? null;

            if ($cups === null) {
                break;
            }

            foreach ($cups as $cup => $points) {
                $submitted = $cup < 3
                    ? $this->wall(0, 14 + 2 * $cup, 0)->addMinutes(3 * $index)
                    : $now->subHours(3)->addMinutes(2 * $index);
                $entry = $this->submit($stage, $entrant, $points, $submitted, heat: $cup + 1);

                // Cup four: the first fourteen verified, the others wait.
                if ($cup < 3 || $index < 14) {
                    $this->verify($entry, $submitted->addMinutes(10));
                }
            }

            if (isset(self::MARIO_KART_PENDING[$index])) {
                $submitted = $index === 18 ? $now->subHours(2) : $now->subMinutes(55 - 12 * ($index - 14));
                $entry = $this->submit($stage, $entrant, self::MARIO_KART_PENDING[$index], $submitted, heat: 4);

                if ($index === 18) {
                    $this->reject($entry, 'Das Foto zeigt den Ergebnisbildschirm von Cup 3, nicht von Cup 4.', $submitted->addMinutes(15));
                }
            }
        }
    }

    /**
     * Two "slow" night pauses on the board (board design §4.2): the desk
     * expects fewer matches overnight. The agenda's own pauses are the
     * Programme slice's (agenda items flagged "pauses tournaments").
     */
    private function pauses(): void
    {
        $brandId = (string) $this->context->brand()->getKey();
        $eventId = (string) $this->event->event->getKey();

        $this->at($this->wall(0, 16, 0), function () use ($brandId, $eventId): void {
            foreach ([[0, 'Nachtruhe, erste Nacht'], [1, 'Nachtruhe, zweite Nacht']] as [$day, $label]) {
                $this->competitionActions()->dispatch(CreatePause::class, $brandId, $eventId, new PauseData(
                    label: $label,
                    startsAt: $this->wall($day, 23, 0)->toIso8601String(),
                    endsAt: $this->wall($day + 1, 8, 0)->toIso8601String(),
                    kind: PauseKind::Slow,
                    slowFactor: 0.3,
                ));
            }
        });
    }

    /**
     * The desk's start of a competition: signups closed, every team checked
     * in where the competition checks in, the field seeded in the order the
     * teams entered, the bracket drawn (a leaderboard is never drawn), and
     * the competition started.
     */
    private function start(Competition $competition, CarbonImmutable $at): Stage
    {
        return $this->at($at, function () use ($competition): Stage {
            $actions = $this->competitionActions();

            if ($competition->refresh()->status === CompetitionStatus::Published) {
                $actions->dispatch(CloseSignup::class, $competition);
            }

            if ($competition->check_in_mode->requiresCheckIn()) {
                foreach ($this->field($competition, EntrantState::Registered) as $entrant) {
                    $actions->dispatch(CheckInEntrant::class, $entrant);
                }
            }

            /** @var Stage $stage */
            $stage = Stage::query()->where('competition_id', $competition->getKey())->orderBy('sequence')->firstOrFail();

            if (! $stage->isLeaderboard()) {
                $order = array_map(fn (Entrant $entrant): string => (string) $entrant->getKey(), $this->field($competition));
                $actions->dispatch(SeedStage::class, $stage, new ManualSeedSource($order));
                $actions->dispatch(GenerateBracket::class, $stage->refresh());
            }

            $actions->dispatch(StartCompetition::class, $competition->refresh());

            return $stage->refresh();
        });
    }

    /**
     * Every round in turn, until no match with both sides is left: each
     * match timed (two at a time, an hour apart), then reported by both
     * captains three quarters of an hour later. The second match of every
     * pair goes to the lower seed.
     *
     * @param  list<CarbonImmutable>  $roundStarts
     */
    private function playOut(Stage $stage, array $roundStarts, int $winnerScore): void
    {
        foreach ($roundStarts as $round => $startsAt) {
            $matches = $this->matches($stage, $round + 1)->filter(fn (CompetitionMatch $match): bool => count($this->sides($match)) === 2)->values();

            foreach ($matches as $index => $match) {
                $this->play($match, $startsAt->addHours(intdiv($index, 2)), upset: $index % 2 === 1, winnerScore: $winnerScore);
            }
        }
    }

    private function play(CompetitionMatch $match, CarbonImmutable $at, bool $upset, int $winnerScore): void
    {
        $this->schedule($match, $at, $at->subHours(2));
        $loserScore = max(0, $winnerScore - 2 - (crc32((string) $match->getKey()) % 4));

        if ($upset) {
            $this->reportBoth($match, $loserScore, $winnerScore, $at->addMinutes(45));

            return;
        }

        $this->reportBoth($match, $winnerScore, $loserScore, $at->addMinutes(45));
    }

    private function schedule(CompetitionMatch $match, CarbonImmutable $at, CarbonImmutable $when): void
    {
        $this->at($when, fn () => $this->competitionActions()->dispatch(ScheduleMatch::class, $match->refresh(), $at));
    }

    /**
     * Both captains report the same score, a couple of minutes apart: the
     * second report agrees and settles the match.
     */
    private function reportBoth(CompetitionMatch $match, int $first, int $second, CarbonImmutable $at): void
    {
        foreach (array_values($this->sides($match)) as $index => $entrantId) {
            $this->report($match, $entrantId, $first, $second, $at->addMinutes(2 * $index));
        }
    }

    /**
     * Only the side that is not `$waitingFor` reports, claiming the win.
     */
    private function reportOnly(CompetitionMatch $match, ?string $waitingFor, CarbonImmutable $at, int $winnerScore, int $loserScore): void
    {
        $sides = array_values($this->sides($match));

        if (count($sides) !== 2) {
            return;
        }

        // The first side in slot order that is not the one still to report.
        $reportingIsFirst = $sides[0] !== $waitingFor;
        $reporting = $reportingIsFirst ? $sides[0] : $sides[1];

        $this->report(
            $match,
            $reporting,
            $reportingIsFirst ? $winnerScore : $loserScore,
            $reportingIsFirst ? $loserScore : $winnerScore,
            $at,
        );
    }

    /**
     * The two captains each claim the win: two reports that differ open a
     * dispute (design §8.2).
     */
    private function disputed(CompetitionMatch $match, CarbonImmutable $at): void
    {
        $sides = array_values($this->sides($match));

        $this->report($match, $sides[0], 3, 2, $at);
        $this->report($match, $sides[1], 2, 3, $at->addMinutes(3));
    }

    /**
     * One captain's report, scores by slot position (the first slot first).
     */
    private function report(CompetitionMatch $match, string $entrantId, int $firstSlotScore, int $secondSlotScore, CarbonImmutable $at): void
    {
        $this->at($at, function () use ($match, $entrantId, $firstSlotScore, $secondSlotScore): void {
            $positions = array_keys($this->sides($match));
            sort($positions);

            /** @var Entrant $entrant */
            $entrant = Entrant::query()->findOrFail($entrantId);

            $this->competitionActions()->dispatch(
                ReportMatchResult::class,
                $match->refresh(),
                $entrant,
                new MatchReportData(scores: [$positions[0] => $firstSlotScore, $positions[1] => $secondSlotScore]),
                $this->captainOf($entrant),
            );
        });
    }

    private function submit(Stage $stage, Entrant $entrant, float $seconds, CarbonImmutable $at, ?int $heat = null): ScoreEntry
    {
        /** @var ScoreEntry */
        return $this->at($at, fn () => $this->competitionActions()->dispatch(
            SubmitScoreEntry::class,
            $stage->refresh(),
            $entrant,
            new ScoreEntryData(value: $seconds, heat: $heat),
            $this->captainOf($entrant),
        ));
    }

    private function verify(ScoreEntry $entry, CarbonImmutable $at): void
    {
        $desk = $this->deskId();

        if ($desk === null) {
            return;
        }

        $this->at($at, fn () => $this->competitionActions()->dispatch(VerifyScoreEntry::class, $entry->refresh(), $desk));
    }

    private function reject(ScoreEntry $entry, string $note, CarbonImmutable $at): void
    {
        $desk = $this->deskId();

        if ($desk === null) {
            return;
        }

        $this->at($at, fn () => $this->competitionActions()->dispatch(RejectScoreEntry::class, $entry->refresh(), $desk, $note));
    }

    private function finish(Competition $competition, CarbonImmutable $at): void
    {
        $this->at($at, fn () => $this->competitionActions()->dispatch(FinishCompetition::class, $competition->refresh()));
    }

    private function competition(string $slug): ?Competition
    {
        return Competition::query()->where('event_id', $this->event->event->getKey())->where('slug', $slug)->first();
    }

    private function hasField(Competition $competition): bool
    {
        return count($this->field($competition)) >= 2;
    }

    /**
     * The entries that hold a slot, in the order the teams entered (ULIDs
     * follow creation, the travelled clock does not move them).
     *
     * @return list<Entrant>
     */
    private function field(Competition $competition, ?EntrantState $only = null): array
    {
        return array_values(Entrant::query()
            ->where('competition_id', $competition->getKey())
            ->whereIn('state', $only === null ? [EntrantState::Registered, EntrantState::CheckedIn] : [$only])
            ->orderBy('id')
            ->get()
            ->all());
    }

    private function entrantNamed(Competition $competition, string $teamName): ?Entrant
    {
        $team = CompetitionTeam::query()->where('event_id', $competition->event_id)->where('name', $teamName)->first();

        return $team === null ? null : Entrant::query()
            ->where('competition_id', $competition->getKey())
            ->where('competition_team_id', $team->getKey())
            ->first();
    }

    /**
     * @return Collection<int, CompetitionMatch>
     */
    private function matches(Stage $stage, int $round): Collection
    {
        return CompetitionMatch::query()
            ->where('stage_id', $stage->getKey())
            ->where('round', $round)
            ->whereIn('state', [MatchState::Pending, MatchState::Scheduled])
            ->orderBy('bracket')
            ->orderBy('position')
            ->get()
            ->toBase();
    }

    /**
     * The match's sides by slot position.
     *
     * @return array<int, string>
     */
    private function sides(CompetitionMatch $match): array
    {
        return MatchSlot::query()
            ->where('competition_match_id', $match->getKey())
            ->whereNotNull('entrant_id')
            ->orderBy('position')
            ->pluck('entrant_id', 'position')
            ->map(strval(...))
            ->all();
    }

    /** The match the winner of `$match` moves on to. */
    private function targetOf(CompetitionMatch $match): ?CompetitionMatch
    {
        $targetId = MatchConnection::query()
            ->where('source_match_id', $match->getKey())
            ->where('source_outcome', 'winner')
            ->value('target_match_id');

        return $targetId === null ? null : CompetitionMatch::query()->whereKey($targetId)->first();
    }

    private function captainOf(Entrant $entrant): string
    {
        /** @var CompetitionTeam $team */
        $team = CompetitionTeam::query()->findOrFail($entrant->competition_team_id);

        return (string) $team->captain()?->user_id;
    }

    private function deskId(): ?string
    {
        $desk = $this->context->members()->get(ShowcasePlayers::DESK_MEMBER - 1);

        return $desk instanceof User ? (string) $desk->getKey() : null;
    }

    /**
     * A wall clock on the event's `$day`-th day (0 = the first) in the
     * event's zone, as an instant in the application's zone: the columns are
     * zone-less and Eloquent writes a Carbon in the zone it carries (#237),
     * so a Europe/Berlin Carbon handed to `ScheduleMatch` would land an hour
     * or two off.
     */
    private function wall(int $day, int $hour, int $minute): CarbonImmutable
    {
        return $this->event->startsAt()
            ->setTimezone(ShowcaseStage::TIMEZONE)
            ->startOfDay()
            ->addDays($day)
            ->setTime($hour, $minute)
            ->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $write
     * @return TReturn
     */
    private function at(CarbonImmutable $moment, Closure $write): mixed
    {
        return $this->context->clock()->at($moment, $write);
    }

    private function competitionActions(): ActionDispatcher
    {
        return $this->context->as('competition');
    }
}

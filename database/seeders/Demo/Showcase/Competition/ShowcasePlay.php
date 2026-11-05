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
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Actions\SeedStage;
use Konventix\Competition\Actions\StartCompetition;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Actions\VerifyScoreEntry;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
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
     * The cup points of the live championship's lobby A in its first three
     * cups, one line per slot: the second and third slot trade the second and
     * third place and share the second in cup three, so the table cannot
     * separate them, and the cut for the next stage (the best two of a lobby)
     * runs through them. The desk has to rule on them (D-CMP-55, #646).
     *
     * @var list<list<int>>
     */
    private const array MARIO_KART_LOBBY_A = [[55, 54, 56], [45, 40, 42], [40, 45, 42], [30, 28, 33]];

    /** How the cups of the other lobbies are priced, first place down. */
    private const array MARIO_KART_CUP_POINTS = [52, 44, 38, 29];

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
     * The grand-prix championship, mid-qualifier (#652, #646): 24 drivers in
     * six lobbies of four, four cups. The qualifier's best two of each lobby
     * go to an intermediate round of three lobbies (twelve drivers), whose
     * lobby winners and the best of the rest (one fill-up) go to a final of
     * four.
     *
     * Cups one to three are in for every lobby, each reported by two drivers
     * of the lobby and so settled. Cup four is half-way: lobbies B and C are
     * settled, D has one report waiting for a second, E has two reports that
     * disagree (the desk decides), A and F are still to drive. Lobby A's
     * second and third driver are level in every tiebreaker, so the cut for
     * the intermediate round runs through a tie the desk has to rule on. The
     * qualifier stays open.
     */
    private function liveMarioKart(): void
    {
        $championship = $this->competition(ShowcaseCompetitions::MARIO_KART_SLUG);

        if ($championship === null || ! $this->hasField($championship)) {
            return;
        }

        $now = CarbonImmutable::now();
        $stage = $this->start($championship, $this->wall(0, 13, 0));

        foreach ([
            [$this->wall(0, 13, 5), 'Zwischenrunde', 12, ['races' => 2, 'advance_per_lobby' => 1, 'advance_fill' => 1]],
            [$this->wall(0, 13, 6), 'Finale', 4, ['races' => 2]],
        ] as [$when, $name, $advance, $rules]) {
            $this->at($when, fn () => $this->competitionActions()->dispatch(AddStage::class, $championship->refresh(), new StageData(
                name: $name,
                format: StageFormat::GrandPrix->value,
                entrySource: StageEntrySource::PreviousStage,
                advanceCount: $advance,
                settings: ShowcaseCompetitions::marioKartRound($rules),
            )));
        }

        $lobbies = CompetitionMatch::query()->where('stage_id', $stage->getKey())->where('round', 1)->orderBy('position')->get()->values()->all();

        foreach ($lobbies as $lobby => $first) {
            for ($cup = 1; $cup <= 3; $cup++) {
                $match = $this->raceOf($stage, $cup, $first->position);
                $line = $this->cupLine($lobby, $cup - 1, count($this->sides($match)));
                $at = $this->wall(0, 12 + 2 * $cup, 0)->addMinutes(4 * $lobby);

                $this->reportCup($match, $line, $at, both: true);
            }
        }

        // Cup four, half-way: the settled ones are over an hour ago, the open
        // ones are minutes old.
        foreach ($lobbies as $lobby => $first) {
            $match = $this->raceOf($stage, 4, $first->position);
            $line = $this->cupLine($lobby, 3, count($this->sides($match)));

            match ($lobby) {
                1, 2 => $this->reportCup($match, $line, $now->subHours(2)->addMinutes(7 * $lobby), both: true),
                3 => $this->reportCup($match, $line, $now->subMinutes(40), both: false),
                4 => $this->reportDisputedCup($match, $line, $now->subMinutes(25)),
                default => null,
            };
        }
    }

    /**
     * What a lobby scored in a cup, one value per slot: lobby A is set by
     * hand ({@see self::MARIO_KART_LOBBY_A}), the others rotate who wins.
     *
     * @return list<int>
     */
    private function cupLine(int $lobby, int $cup, int $drivers): array
    {
        if ($lobby === 0 && $cup < 3) {
            return array_map(fn (array $line): int => $line[$cup], self::MARIO_KART_LOBBY_A);
        }

        $line = [];

        for ($slot = 0; $slot < $drivers; $slot++) {
            $rank = ($slot + $cup + $lobby) % 4;
            $line[] = self::MARIO_KART_CUP_POINTS[$rank] + (($lobby * 7 + $cup * 3 + $slot * 5) % 4);
        }

        return $line;
    }

    private function raceOf(Stage $stage, int $race, int $lobby): CompetitionMatch
    {
        return CompetitionMatch::query()
            ->where('stage_id', $stage->getKey())
            ->where('round', $race)
            ->where('position', $lobby)
            ->firstOrFail();
    }

    /**
     * Drivers of a lobby report the points they have on the result screen:
     * all of them for a settled cup, only the first for one that waits for a
     * second report.
     *
     * @param  list<int>  $line  per slot, in slot order
     */
    private function reportCup(CompetitionMatch $match, array $line, CarbonImmutable $at, bool $both): void
    {
        $positions = array_keys($this->sides($match));
        sort($positions);
        $scores = array_combine($positions, $line);
        $drivers = array_values($this->sides($match));

        foreach (array_slice($drivers, 0, $both ? 2 : 1) as $index => $entrantId) {
            $this->at($at->addMinutes(2 * $index), function () use ($match, $entrantId, $scores): void {
                /** @var Entrant $entrant */
                $entrant = Entrant::query()->findOrFail($entrantId);

                $this->competitionActions()->dispatch(
                    ReportMatchResult::class,
                    $match->refresh(),
                    $entrant,
                    new MatchReportData(scores: $scores),
                    $this->captainOf($entrant),
                );
            });
        }
    }

    /**
     * Two drivers of the lobby report different totals: the desk decides.
     *
     * @param  list<int>  $line
     */
    private function reportDisputedCup(CompetitionMatch $match, array $line, CarbonImmutable $at): void
    {
        $positions = array_keys($this->sides($match));
        sort($positions);
        $drivers = array_values($this->sides($match));
        $claims = [array_combine($positions, $line), array_combine($positions, array_reverse($line))];

        foreach (array_slice($drivers, 0, 2) as $index => $entrantId) {
            $this->at($at->addMinutes(3 * $index), function () use ($match, $entrantId, $claims, $index): void {
                /** @var Entrant $entrant */
                $entrant = Entrant::query()->findOrFail($entrantId);

                $this->competitionActions()->dispatch(
                    ReportMatchResult::class,
                    $match->refresh(),
                    $entrant,
                    new MatchReportData(scores: $claims[$index]),
                    $this->captainOf($entrant),
                );
            });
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

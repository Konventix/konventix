<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\AdvanceBracket;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Actions\StartCompetition;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\Event\Models\Event;
use Konventix\Platform\Models\StaticPage;
use Konventix\Registration\Models\Registration;

/**
 * Two eight-team brackets in the two states a tournament desk actually shows.
 *
 * The Main Cup is played to the final, because single-elimination standings
 * only exist once the final is decided — you finish where you were knocked
 * out, and a half-played bracket has knocked nobody out for good. The Side
 * Bracket is generated and its first round scheduled but unplayed: matches on
 * the clock, nothing recorded yet.
 *
 * Entry goes through `EnterCompetition`, which checks the eligibility read
 * model — so the entrants are people who actually hold a ticket in their own
 * name for this event (D-CMP-40), and a demo where they did not would be
 * checking nothing. A booking's tickets are anonymous until somebody is named
 * on them, so each candidate says "this one is mine" first, the way a buyer
 * does on the ticket page (`AssignHolder`). That is also why this slice runs
 * after registrations and the admission slice, and why the field is drawn
 * through the same gate (#327).
 *
 * Two disciplines, because the kinds behave differently (ADR-0024): a quiz
 * needs no GameOps reference at all, a video game carries one.
 *
 * Idempotent per competition slug.
 */
final class DemoCompetitionSeeder
{
    /** A power of two: single elimination with no byes reads best in a demo. */
    private const int FIELD_SIZE = 8;

    public function __construct(
        private readonly EnterCompetition $enter,
        private readonly GenerateBracket $generateBracket,
        private readonly ScheduleMatch $scheduleMatch,
        private readonly RecordMatchResult $recordResult,
        private readonly AdvanceBracket $advanceBracket,
        private readonly CalculateStandings $calculateStandings,
        private readonly CloseSignup $closeSignup,
        private readonly StartCompetition $startCompetition,
        private readonly EnsureStagePlan $plans,
        private readonly CreatePause $createPause,
        private readonly AddStage $addStage,
        private readonly AssignHolder $assignHolder,
    ) {}

    /**
     * Whether the person passes the entry gate, after naming themself on a
     * ticket of their own booking if they hold none yet. A person already past
     * the gate is left alone, and one whose admissions are all named, revoked
     * or somebody else's stays out.
     */
    private function mayEnter(Event $event, string $userId): bool
    {
        $eventId = (string) $event->getKey();

        if (EligibleRegistration::userMayEnter($event->brand_id, $eventId, $userId)) {
            return true;
        }

        $ticket = Admission::query()
            ->where('event_id', $eventId)
            ->where('buyer_user_id', $userId)
            ->whereNull('holder_user_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->orderBy('id')
            ->first();

        if ($ticket === null) {
            return false;
        }

        $this->assignHolder->handle($ticket, $userId, AssignHolder::ACTOR_MANAGER, $userId);

        return EligibleRegistration::userMayEnter($event->brand_id, $eventId, $userId);
    }

    /**
     * @param  Collection<int, Registration>  $confirmed
     */
    public function handle(Event $event, Collection $confirmed): void
    {
        $slug = Str::slug($event->slug.'-main-cup');

        if (Competition::query()->where('slug', $slug)->exists()) {
            return;
        }

        // Asked of Competition's own gate, the one `EnterCompetition` applies,
        // rather than trusted from the confirmed snapshot (#327). A confirmed
        // registration is not the same fact as being allowed in: the
        // compliance slice's deletion request anonymizes a registrant, which
        // leaves their registration confirmed but takes them out of the
        // eligibility read model — so a re-run of the seed used to hand that
        // person to `EnterCompetition`, and fail whenever the random draw put
        // them in the field. On a first run everybody passes and the field is
        // what it always was. Since D-CMP-40 the gate is a ticket in one's own
        // name and a booking's tickets start anonymous, so a candidate first
        // names themself on one of their own; the walk stops once the field is
        // full rather than naming every registrant.
        $players = $confirmed
            ->pluck('registrant_user_id')
            ->filter()
            ->unique()
            ->lazy()
            ->filter(fn (string $userId): bool => $this->mayEnter($event, $userId))
            ->take(self::FIELD_SIZE)
            ->values()
            ->collect();

        if ($players->count() < self::FIELD_SIZE) {
            return;
        }

        // The quiz exists to show a non-video-game discipline; nothing is
        // played on it, which is a legitimate state for a signup-open side
        // event.
        Discipline::factory()->create([
            'kind' => DisciplineKind::Quiz,
            'name' => 'Pub quiz',
            'slug' => Str::slug($event->slug.'-pub-quiz'),
            'team_size' => 4,
            'avg_match_minutes' => 45,
        ]);

        $discipline = Discipline::factory()->videoGame()->create([
            'name' => 'Rocket Cars',
            'slug' => Str::slug($event->slug.'-rocket-cars'),
            'team_size' => 1,
            'avg_match_minutes' => 20,
        ]);

        $field = $players->take(self::FIELD_SIZE);

        $mainCup = $this->seedBracket($event, $discipline->getKey(), 'Main Cup', $slug, $field);

        if ($mainCup === null) {
            return;
        }

        // Played out, round by round, until the final decides it — the only
        // point at which single-elimination standings exist at all.
        $this->playThrough($mainCup, $event);

        $this->calculateStandings->handle($mainCup->refresh());

        // The other half of a tournament desk: a bracket drawn and timetabled,
        // with nothing recorded against it yet.
        $side = $this->seedBracket(
            $event,
            $discipline->getKey(),
            'Side Bracket',
            Str::slug($event->slug.'-side-bracket'),
            $field,
        );

        if ($side !== null) {
            $this->scheduleRound($side, $event, round: 1, at: 16);
        }

        $this->seedBoard($event, $discipline->getKey(), $field);

        $this->seedTournamentsPage($event, $mainCup);
    }

    /**
     * A page of the brand that advertises the event's tournaments with the four
     * blocks Competition registers (D-CMP-46): the competition list, the signup
     * countdown and the single-competition widget for the open Time Trial, and
     * the participant list of the played Main Cup. The blocks name the event and
     * the competitions by ULID, so the page exists only after they do; it is the
     * demo's proof that the blocks render end to end. Idempotent per slug.
     */
    private function seedTournamentsPage(Event $event, Stage $mainCup): void
    {
        $timeTrial = Competition::query()->firstWhere('slug', Str::slug($event->slug.'-time-trial'));

        if ($timeTrial === null) {
            return;
        }

        StaticPage::query()->firstOrCreate(
            ['slug' => 'tournaments'],
            [
                'title' => 'Tournaments',
                'published_at' => now(),
                'blocks' => [
                    ['type' => 'competition-list', 'data' => ['eventId' => (string) $event->getKey(), 'heading' => null]],
                    ['type' => 'competition-signup-countdown', 'data' => ['competitionId' => $timeTrial->getKey(), 'label' => null]],
                    ['type' => 'competition-widget', 'data' => ['competitionId' => $timeTrial->getKey(), 'heading' => null]],
                    ['type' => 'competition-participants', 'data' => ['competitionId' => $mainCup->competition_id, 'heading' => 'Main Cup field', 'showMembers' => true]],
                ],
            ],
        );
    }

    /**
     * A competition with its field entered and its bracket drawn, or null when
     * the field could not be filled.
     *
     * @param  Collection<int, string>  $players
     */
    private function seedBracket(
        Event $event,
        string $disciplineId,
        string $name,
        string $slug,
        Collection $players,
        string $format = 'single_elimination',
    ): ?Stage {
        $competition = Competition::factory()
            ->forEvent($event->getKey())
            ->create([
                'discipline_id' => $disciplineId,
                'name' => $name,
                'slug' => $slug,
            ]);

        if ($this->seedEntrants($competition, $players)->count() < self::FIELD_SIZE) {
            return null;
        }

        // The organizer's order of work (design §4): entering needs an open
        // signup (`EnterCompetition`), so the field is assembled while the
        // competition is `Published`; the bracket is drawn once signup is
        // closed (`GuardsCompetitionLifecycle`), and results are recorded
        // once it is `Running`, which in turn needs a drawn stage. Through
        // the lifecycle Actions rather than a status write, so the demo walks
        // the transitions — and their guards — the product walks.
        $competition = $this->closeSignup->handle($competition);

        $stage = Stage::factory()->format($format)->create([
            'competition_id' => $competition->getKey(),
            'name' => 'Playoffs',
        ]);

        $this->generateBracket->handle($stage);

        $this->startCompetition->handle($competition->refresh());

        return $stage;
    }

    /**
     * What the competition board needs to have something to say (board
     * design §11): a night slow pause and two stop pauses, a group stage
     * into single-elimination playoffs with group A played out, a double
     * elimination bracket, a leaderboard, overlapping rosters (the same
     * field everywhere), and a plan row for every seeded stage.
     *
     * @param  Collection<int, string>  $field
     */
    private function seedBoard(Event $event, string $disciplineId, Collection $field): void
    {
        $opening = CarbonImmutable::instance($event->startsAtInstant());
        $eventId = (string) $event->getKey();

        foreach ([
            ['Opening', $opening->addHours(1), $opening->addHours(2), 'stop', null],
            ['Quiz', $opening->addHours(26), $opening->addHours(27), 'stop', null],
            ['Night', $opening->addHours(8), $opening->addHours(15), 'slow', 0.3],
        ] as [$label, $from, $to, $kind, $factor]) {
            try {
                $this->createPause->handle($event->brand_id, $eventId, PauseData::from([
                    'label' => $label,
                    'startsAt' => $from->toIso8601String(),
                    'endsAt' => $to->toIso8601String(),
                    'kind' => $kind,
                    'slowFactor' => $factor,
                ]));
            } catch (BoardWriteRefusedException) {
                // A seeded event that is already over takes no pauses.
            }
        }

        $groups = $this->seedBracket($event, $disciplineId, 'Group Cup', Str::slug($event->slug.'-group-cup'), $field, 'group_stage');

        if ($groups !== null) {
            foreach (CompetitionMatch::withoutBrandScope()->where('brand_id', $event->brand_id)->where('stage_id', $groups->id)->where('bracket', 'group-A')->get() as $match) {
                $sides = MatchSlot::withoutBrandScope()->where('brand_id', $event->brand_id)->where('competition_match_id', $match->id)->orderBy('position')->pluck('entrant_id')->all();
                $this->recordResult->handle($match, [$sides[0] => 1, $sides[1] => 0], $sides[0]);
            }

            $this->addStage->handle(
                Competition::withoutBrandScope()->where('brand_id', $event->brand_id)->findOrFail($groups->competition_id),
                StageData::from(['name' => 'Playoffs', 'format' => 'single_elimination', 'entrySource' => 'previous_stage', 'advanceCount' => 4]),
            );
        }

        $this->seedBracket($event, $disciplineId, 'Double Trouble', Str::slug($event->slug.'-double-trouble'), $field, 'double_elimination');

        $leaderboard = Competition::factory()->forEvent($event->getKey())->create([
            'discipline_id' => $disciplineId,
            'name' => 'Time Trial',
            'slug' => Str::slug($event->slug.'-time-trial'),
        ]);
        Stage::factory()->leaderboard()->create(['competition_id' => $leaderboard->getKey(), 'name' => 'Leaderboard']);

        Stage::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->whereIn('competition_id', Competition::withoutBrandScope()->where('brand_id', $event->brand_id)->where('event_id', $eventId)->select('id'))
            ->get()
            ->each(fn (Stage $stage) => $this->plans->handle($stage));
    }

    /**
     * Every entrant is a team, solo players included (D-CMP-13): one shape
     * means the bracket engine never branches on whether a side is a person
     * or a squad.
     *
     * @param  Collection<int, string>  $userIds
     * @return Collection<int, Entrant>
     */
    private function seedEntrants(Competition $competition, Collection $userIds): Collection
    {
        return $userIds->values()->map(function (string $userId, int $index) use ($competition): Entrant {
            $name = 'Team '.($index + 1);

            // Teams are per event, not per competition (D-CMP-14), and their
            // names are unique within one — so a second bracket of the same
            // field enters the same teams rather than inventing new ones.
            $team = CompetitionTeam::query()
                ->where('event_id', $competition->event_id)
                ->firstWhere('name', $name)
                ?? CompetitionTeam::factory()
                    ->forEvent($competition->event_id)
                    ->create(['name' => $name]);

            $entrant = $this->enter->handle($competition, $team, [$userId]);

            // Seeding is the field's ordering, and the bracket is built from
            // it — without seeds round one would pair by creation order.
            $entrant->forceFill(['seed' => $index + 1])->save();

            return $entrant;
        });
    }

    /**
     * Every round in order: each match is scheduled, then decided, then the
     * winner is advanced along the graph. Advancing is a separate act because
     * the bracket edges — not the result — decide where a winner goes, and the
     * next round has no field until it has happened.
     */
    private function playThrough(Stage $stage, Event $event): void
    {
        for ($round = 1; $round <= self::FIELD_SIZE; $round++) {
            $matches = $this->pendingMatches($stage, $round);

            if ($matches->isEmpty()) {
                return;
            }

            foreach ($matches as $index => $match) {
                $slots = MatchSlot::query()
                    ->where('competition_match_id', $match->getKey())
                    ->orderBy('position')
                    ->get();

                if ($slots->count() < 2 || $slots->contains(fn (MatchSlot $slot): bool => $slot->entrant_id === null)) {
                    continue;
                }

                $this->scheduleMatch->handle(
                    $match,
                    $this->kickOff($event, 10 + $round, $index),
                );

                // The lower half wins the second match of every round; a
                // bracket where the seeding always holds makes a standings
                // table nobody needs to read.
                $winner = $index === 1 ? $slots[1] : $slots[0];
                $loser = $index === 1 ? $slots[0] : $slots[1];

                $this->recordResult->handle(
                    $match->refresh(),
                    [$winner->entrant_id => 3, $loser->entrant_id => 1],
                    $winner->entrant_id,
                );

                $this->advanceBracket->handle($match->refresh());
            }
        }
    }

    /**
     * One round given a kick-off time and nothing else.
     */
    private function scheduleRound(Stage $stage, Event $event, int $round, int $at): void
    {
        foreach ($this->pendingMatches($stage, $round) as $index => $match) {
            $this->scheduleMatch->handle($match, $this->kickOff($event, $at, $index));
        }
    }

    /**
     * @return Collection<int, CompetitionMatch>
     */
    private function pendingMatches(Stage $stage, int $round): Collection
    {
        return CompetitionMatch::query()
            ->where('stage_id', $stage->getKey())
            ->where('round', $round)
            ->where('state', MatchState::Pending)
            ->orderBy('position')
            ->get();
    }

    private function kickOff(Event $event, int $hour, int $index): CarbonInterface
    {
        return $event->starts_at->copy()->addDay()->setTime($hour, 0)->addMinutes($index * 30);
    }
}

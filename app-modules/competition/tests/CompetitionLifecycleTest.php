<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Konventix\Competition\Actions\CancelCompetition;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\PublishCompetition;
use Konventix\Competition\Actions\ReopenSignup;
use Konventix\Competition\Actions\StartCompetition;
use Konventix\Competition\Actions\UnpublishCompetition;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Competition\Events\SignupClosed;
use Konventix\Competition\Events\SignupOpened;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;

/**
 * The competition lifecycle (D-CMP-15, design §4): the transition table on
 * `CompetitionStatus`, the Actions that consult it, the two preconditions on
 * `start`, and the contract events each move emits.
 *
 * Also the consequence of design §7.1 — `competitions.format` is gone and
 * `GenerateBracket` reads the stage, which it always did.
 *
 * Helper names are process-global across every module (.ai/rules/tests.md);
 * the ones only this file uses are prefixed `lifecycleTest`.
 */
function lifecycleTestGeneratedStage(Competition $competition): Stage
{
    return Stage::factory()->create([
        'competition_id' => $competition->getKey(),
        'generated_at' => now(),
    ]);
}

/**
 * A draft competition with an undrawn single-elimination stage of eight (no
 * entrants yet, no max), from 18:00: 65 + 80 + 95 minutes projects to 22:00
 * (the fixture `CompetitionEndProjectedTest.php` pins). `EnsureStagePlan`
 * gives the stage the plan row `CompetitionTimeline` reads.
 */
function lifecycleTestCompetitionWithStage(): Competition
{
    $competition = Competition::factory()->status(CompetitionStatus::Draft)->create([
        'starts_at' => '2026-11-20 18:00:00',
        'max_entrants' => null,
        'discipline_id' => Discipline::factory()->create(['avg_match_minutes' => 30])->id,
    ]);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);
    app(EnsureStagePlan::class)->handle($stage);

    return $competition;
}

it('names exactly the transitions design §4 draws', function (): void {
    expect(CompetitionStatus::Draft->allowedTransitions())
        ->toBe([CompetitionStatus::Published, CompetitionStatus::Cancelled])
        ->and(CompetitionStatus::Published->allowedTransitions())
        ->toBe([CompetitionStatus::Draft, CompetitionStatus::SignupClosed, CompetitionStatus::Cancelled])
        ->and(CompetitionStatus::SignupClosed->allowedTransitions())
        ->toBe([CompetitionStatus::Published, CompetitionStatus::Running, CompetitionStatus::Cancelled])
        ->and(CompetitionStatus::Running->allowedTransitions())
        ->toBe([CompetitionStatus::Finished, CompetitionStatus::Cancelled])
        // Finished is the one state Cancelled is not reachable from: a
        // tournament played to its end is history.
        ->and(CompetitionStatus::Finished->allowedTransitions())->toBe([])
        ->and(CompetitionStatus::Cancelled->allowedTransitions())->toBe([]);
});

it('walks draft to finished and emits one contract event per move', function (): void {
    $this->withBrand();

    Event::fake([
        CompetitionPublished::class,
        SignupOpened::class,
        SignupClosed::class,
        CompetitionStarted::class,
        CompetitionFinished::class,
    ]);

    $competition = Competition::factory()->status(CompetitionStatus::Draft)->create();

    app(PublishCompetition::class)->handle($competition);
    expect($competition->refresh()->status)->toBe(CompetitionStatus::Published)
        // `published_at` is the timestamp of the transition, never the state.
        ->and($competition->published_at)->not->toBeNull();

    app(CloseSignup::class)->handle($competition);
    expect($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);

    lifecycleTestGeneratedStage($competition);

    app(StartCompetition::class)->handle($competition);
    expect($competition->refresh()->status)->toBe(CompetitionStatus::Running);

    app(FinishCompetition::class)->handle($competition);
    expect($competition->refresh()->status)->toBe(CompetitionStatus::Finished);

    Event::assertDispatched(CompetitionPublished::class, fn (CompetitionPublished $e): bool => $e->competitionId === $competition->id
        && $e->eventId === $competition->event_id
        && $e->disciplineId === $competition->discipline_id
        && $e->brandId === $competition->brand_id
        && $e->status === 'published');
    // The factory's window is open, so publishing opened signup with it.
    Event::assertDispatched(SignupOpened::class);
    Event::assertDispatched(SignupClosed::class);
    Event::assertDispatched(CompetitionStarted::class);
    Event::assertDispatched(CompetitionFinished::class, fn (CompetitionFinished $e): bool => $e->status === 'finished');
});

it('unpublishes back to draft and reopens signup', function (): void {
    $this->withBrand();

    Event::fake([SignupOpened::class]);

    $competition = Competition::factory()->status(CompetitionStatus::Published)->create();

    app(UnpublishCompetition::class)->handle($competition);
    expect($competition->refresh()->status)->toBe(CompetitionStatus::Draft)
        ->and($competition->published_at)->toBeNull();

    app(PublishCompetition::class)->handle($competition);
    app(CloseSignup::class)->handle($competition);
    app(ReopenSignup::class)->handle($competition);

    expect($competition->refresh()->status)->toBe(CompetitionStatus::Published);

    // Twice: once on the publish into an open window, once on the reopen —
    // design §4 names both as causes.
    Event::assertDispatchedTimes(SignupOpened::class, 2);
});

it('announces an unpublish once, with the event and brand it left', function (): void {
    $this->withBrand();

    Event::fake([CompetitionPublished::class, CompetitionUnpublished::class, SignupOpened::class]);

    $this->travelTo(CarbonImmutable::parse('2026-10-01T10:00:00Z'));

    $competition = Competition::factory()->status(CompetitionStatus::Draft)->create();

    app(PublishCompetition::class)->handle($competition);

    // Nothing was taken back yet: publishing is not an unpublish.
    Event::assertNotDispatched(CompetitionUnpublished::class);

    $this->travelTo(CarbonImmutable::parse('2026-10-01T10:15:00Z'));

    app(UnpublishCompetition::class)->handle($competition);

    Event::assertDispatchedTimes(CompetitionUnpublished::class, 1);
    Event::assertDispatched(CompetitionUnpublished::class, fn (CompetitionUnpublished $e): bool => $e->competitionId === $competition->id
        && $e->eventId === $competition->event_id
        && $e->brandId === $competition->brand_id
        // The clock stood at 10:15:00 UTC when the unpublish ran; the app
        // timezone is UTC, so toIso8601String() writes the +00:00 offset.
        && $e->unpublishedAt === '2026-10-01T10:15:00+00:00');
});

it('announces nothing when an unpublish is refused', function (): void {
    $this->withBrand();

    Event::fake([CompetitionUnpublished::class]);

    $competition = Competition::factory()->status(CompetitionStatus::SignupClosed)->create();

    // SignupClosed → Draft is not an arrow of design §4: the way back from a
    // closed signup is reopen, to Published.
    expect(fn () => app(UnpublishCompetition::class)->handle($competition))
        ->toThrow(IllegalCompetitionStateTransitionException::class);

    expect($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);
    Event::assertNotDispatched(CompetitionUnpublished::class);
});

/*
 * Final review, I1: the first publish is the moment a scheduled
 * competition's end can reach Agenda — before this fix, `AnnounceProjectedEnd`
 * refused a draft and `PublishCompetition` announced nothing, so the block
 * stayed open-ended until some other write happened to re-announce it.
 * Events run for real here (only `SignupOpened` is faked) so Agenda's own
 * listener, `ProjectProgrammeCompetition`, really creates and fills
 * `agenda_competitions` — the read model `ProgrammeCompetitionEndTest.php`
 * owns, reached here only through the raw table (ADR-0004: no module
 * imports another's model, tests included).
 */
it('publishing a scheduled competition announces its projected end into Agenda\'s row', function (): void {
    // Before the competition's start: the projection reads the clock, and the event day has passed (SX31).
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->withBrand();
    Event::fake([SignupOpened::class]);

    $competition = lifecycleTestCompetitionWithStage();

    app(PublishCompetition::class)->handle($competition);

    expect($competition->refresh()->projected_ends_at_announced?->toIso8601String())
        ->toBe('2026-11-20T22:00:00+00:00');

    $row = DB::table('agenda_competitions')->where('competition_id', $competition->id)->first();
    expect($row)->not->toBeNull()
        ->and(CarbonImmutable::parse($row->ends_at)->utc()->toIso8601String())
        ->toBe('2026-11-20T22:00:00+00:00');
});

it('clears the projected end marker on unpublish, and republishing restores Agenda\'s end', function (): void {
    // Before the competition's start: the projection reads the clock, and the event day has passed (SX31).
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->withBrand();
    Event::fake([SignupOpened::class]);

    $competition = lifecycleTestCompetitionWithStage();

    app(PublishCompetition::class)->handle($competition);
    expect($competition->refresh()->projected_ends_at_announced)->not->toBeNull();

    app(UnpublishCompetition::class)->handle($competition);
    expect($competition->refresh()->projected_ends_at_announced)->toBeNull()
        ->and(DB::table('agenda_competitions')->where('competition_id', $competition->id)->exists())->toBeFalse();

    app(PublishCompetition::class)->handle($competition->refresh());

    expect($competition->refresh()->projected_ends_at_announced?->toIso8601String())
        ->toBe('2026-11-20T22:00:00+00:00');

    $row = DB::table('agenda_competitions')->where('competition_id', $competition->id)->first();
    expect($row)->not->toBeNull()
        ->and(CarbonImmutable::parse($row->ends_at)->utc()->toIso8601String())
        ->toBe('2026-11-20T22:00:00+00:00');
});

it('competition:announce-competitions restores a projected end Agenda\'s row lost', function (): void {
    // Before the competition's start: the projection reads the clock, and the event day has passed (SX31).
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->withBrand();
    Event::fake([SignupOpened::class]);

    $competition = lifecycleTestCompetitionWithStage();
    app(PublishCompetition::class)->handle($competition);

    DB::table('agenda_competitions')->where('competition_id', $competition->id)->update(['ends_at' => null]);
    expect(DB::table('agenda_competitions')->where('competition_id', $competition->id)->value('ends_at'))->toBeNull();

    $this->artisan('competition:announce-competitions')->assertSuccessful();

    $endsAt = DB::table('agenda_competitions')->where('competition_id', $competition->id)->value('ends_at');
    expect($endsAt)->not->toBeNull()
        ->and(CarbonImmutable::parse($endsAt)->utc()->toIso8601String())->toBe('2026-11-20T22:00:00+00:00');
});

/*
 * Provider-order regression (final review, carried from the slice 3 final
 * review): P3's re-announce and P8's stale-end guard both react to
 * `CompetitionRescheduled`, but from two different modules' listeners —
 * `php artisan event:list` currently orders Agenda's
 * `ProjectProgrammeCompetition::handleRescheduled` before Competition's own
 * `RefreshBoard::handle` for this event, and that order is exactly what keeps
 * this correct: Agenda's row already carries the new `starts_at` by the time
 * `RefreshBoard` computes and re-announces the fresh end, so P8's guard in
 * `handleEndProjected` compares the fresh end against the *new* start, not
 * the stale one. Reversed, the fresh end would read as earlier than Agenda's
 * still-old start and get silently dropped, leaving the row's end far in the
 * future instead of the fresh one the move provoked.
 *
 * Fired for real, through the actual registered listeners — not staged by
 * hand with two bare `event()` calls the way the tests above pin P3/P8 — and
 * moving the start *earlier* rather than later past the stored end, the
 * direction the carried item named as untested.
 */
it('moving a competition\'s start earlier re-announces a fresh end through the real listeners, not a stale one', function (): void {
    // Before the competition's start: the projection reads the clock, and the event day has passed (SX31).
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->withBrand();
    Event::fake([SignupOpened::class]);

    $competition = lifecycleTestCompetitionWithStage();
    app(PublishCompetition::class)->handle($competition);
    $competition->refresh();

    $before = DB::table('agenda_competitions')->where('competition_id', $competition->id)->first();
    expect(CarbonImmutable::parse($before->starts_at)->utc()->toIso8601String())->toBe('2026-11-20T18:00:00+00:00')
        ->and(CarbonImmutable::parse($before->ends_at)->utc()->toIso8601String())->toBe('2026-11-20T22:00:00+00:00');

    $data = CompetitionData::validateAndCreate(competitionAdminPayload(
        $competition->event_id,
        (string) $competition->discipline_id,
        ['maxEntrants' => null, 'startsAt' => '2026-11-20T14:00:00+00:00'],
    ));

    app(UpdateCompetition::class)->handle($competition, $data);

    $row = DB::table('agenda_competitions')->where('competition_id', $competition->id)->first();
    $startsAt = CarbonImmutable::parse($row->starts_at)->utc();
    $endsAt = CarbonImmutable::parse($row->ends_at)->utc();

    expect($startsAt->toIso8601String())->toBe('2026-11-20T14:00:00+00:00')
        ->and($endsAt->greaterThanOrEqualTo($startsAt))->toBeTrue()
        // The fresh end the earlier start provokes (14:00 + the same 4h the
        // fixture's docblock names), not a stale one left over from before
        // the move.
        ->and($endsAt->toIso8601String())->toBe('2026-11-20T18:00:00+00:00');
});

it('carries the competition slug on CompetitionPublished', function (): void {
    $this->withBrand();

    Event::fake([CompetitionPublished::class, SignupOpened::class]);

    $competition = Competition::factory()->status(CompetitionStatus::Draft)->create([
        'name' => 'Main Cup',
        'slug' => 'main-cup-2026',
    ]);

    app(PublishCompetition::class)->handle($competition);

    Event::assertDispatched(CompetitionPublished::class, fn (CompetitionPublished $e): bool => $e->competitionId === $competition->id
        && $e->name === 'Main Cup'
        // The slug as stored, not one re-derived from the name ('main-cup').
        && $e->slug === 'main-cup-2026');
});

it('cancels from every state but finished', function (): void {
    $this->withBrand();

    Event::fake([CompetitionCancelled::class]);

    foreach ([
        CompetitionStatus::Draft,
        CompetitionStatus::Published,
        CompetitionStatus::SignupClosed,
        CompetitionStatus::Running,
    ] as $status) {
        $competition = Competition::factory()->status($status)->create();

        app(CancelCompetition::class)->handle($competition);

        expect($competition->refresh()->status)->toBe(CompetitionStatus::Cancelled);
    }

    Event::assertDispatchedTimes(CompetitionCancelled::class, 4);

    $finished = Competition::factory()->status(CompetitionStatus::Finished)->create();

    expect(fn () => app(CancelCompetition::class)->handle($finished))
        ->toThrow(IllegalCompetitionStateTransitionException::class);
});

it('throws on an illegal transition rather than writing the state', function (): void {
    $this->withBrand();

    $published = Competition::factory()->status(CompetitionStatus::Published)->create();

    // Published → Finished is not an arrow: a tournament has to be started
    // before it can be over.
    expect(fn () => app(FinishCompetition::class)->handle($published))
        ->toThrow(IllegalCompetitionStateTransitionException::class);

    expect($published->refresh()->status)->toBe(CompetitionStatus::Published);

    $finished = Competition::factory()->status(CompetitionStatus::Finished)->create();

    expect(fn () => app(PublishCompetition::class)->handle($finished))
        ->toThrow(IllegalCompetitionStateTransitionException::class);

    $draft = Competition::factory()->status(CompetitionStatus::Draft)->create();

    expect(fn () => app(StartCompetition::class)->handle($draft))
        ->toThrow(IllegalCompetitionStateTransitionException::class);
});

it('refuses to start before a stage has been generated', function (): void {
    $this->withBrand();

    Event::fake([CompetitionStarted::class]);

    $competition = Competition::factory()->status(CompetitionStatus::SignupClosed)->create();

    // No stage at all.
    expect(fn () => app(StartCompetition::class)->handle($competition))
        ->toThrow(IllegalCompetitionStateTransitionException::class);

    // A stage that exists but was never drawn is no better: the desk would
    // show an empty board.
    Stage::factory()->create(['competition_id' => $competition->getKey()]);

    expect(fn () => app(StartCompetition::class)->handle($competition))
        ->toThrow(IllegalCompetitionStateTransitionException::class);

    expect($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);
    Event::assertNotDispatched(CompetitionStarted::class);
});

it('refuses to start while a roster is incomplete', function (): void {
    // Design §5.4: an incomplete entrant holds a slot until the organizer
    // fills it from the interested list or declines it. Starting over one
    // would seed a team that cannot field itself.
    $this->withBrand();

    $competition = Competition::factory()->status(CompetitionStatus::SignupClosed)->create();
    lifecycleTestGeneratedStage($competition);

    Entrant::factory()->create([
        'competition_id' => $competition->getKey(),
        'state' => EntrantState::Incomplete,
    ]);

    expect(fn () => app(StartCompetition::class)->handle($competition))
        ->toThrow(IllegalCompetitionStateTransitionException::class);

    expect($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);
});

it('carries the size of the field on SignupClosed, incomplete rosters included', function (): void {
    $this->withBrand();

    Event::fake([SignupClosed::class]);

    $competition = Competition::factory()->status(CompetitionStatus::Published)->create();

    Entrant::factory()->count(2)->create([
        'competition_id' => $competition->getKey(),
        'state' => EntrantState::Registered,
    ]);
    Entrant::factory()->create([
        'competition_id' => $competition->getKey(),
        'state' => EntrantState::Incomplete,
    ]);
    // Withdrawn holds no slot and must not be counted.
    Entrant::factory()->create([
        'competition_id' => $competition->getKey(),
        'state' => EntrantState::Withdrawn,
    ]);

    app(CloseSignup::class)->handle($competition);

    Event::assertDispatched(SignupClosed::class, fn (SignupClosed $e): bool => $e->competitionId === $competition->id
        && $e->eventId === $competition->event_id
        && $e->brandId === $competition->brand_id
        && $e->entrantCount === 3);
});

it('derives signup from the state, not from the window alone', function (): void {
    $this->withBrand();

    $competition = Competition::factory()->status(CompetitionStatus::SignupClosed)->create();

    // The window still says open; the state is what closed signup.
    expect($competition->signup_closes_at?->isFuture())->toBeTrue()
        ->and($competition->signupIsOpen())->toBeFalse();

    $draft = Competition::factory()->status(CompetitionStatus::Draft)->create();
    expect($draft->signupIsOpen())->toBeFalse();

    $published = Competition::factory()->status(CompetitionStatus::Published)->create();
    expect($published->signupIsOpen())->toBeTrue();
});

it('generates a bracket from the stage now that competitions.format is gone', function (): void {
    // Design §7.1: the format moved to the stage. `GenerateBracket` always
    // read it there, so dropping the column reaches no engine code.
    $this->withBrand();

    expect(Schema::hasColumn('competitions', 'format'))->toBeFalse()
        ->and(Schema::hasColumn('competitions', 'status'))->toBeTrue()
        ->and(Schema::hasColumn('competitions', 'starts_at'))->toBeTrue();

    $competition = Competition::factory()->status(CompetitionStatus::SignupClosed)->create();

    Entrant::factory()->count(4)->create([
        'competition_id' => $competition->getKey(),
        'state' => EntrantState::Registered,
    ]);

    $stage = Stage::factory()->format('single_elimination')->create([
        'competition_id' => $competition->getKey(),
    ]);

    $plan = app(GenerateBracket::class)->handle($stage);

    expect($plan->matches)->toHaveCount(3)
        ->and($stage->refresh()->isGenerated())->toBeTrue();

    // And the competition can now start, which is the whole point of the
    // precondition.
    app(StartCompetition::class)->handle($competition);

    expect($competition->refresh()->status)->toBe(CompetitionStatus::Running);
});

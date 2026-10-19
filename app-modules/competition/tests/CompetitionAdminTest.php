<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * The competition console (design §9) and the lifecycle endpoint behind its
 * buttons (§4) on the operator host.
 *
 * Every row is created **before** the admin-host request: such a request
 * resolves no brand and `BrandScope` hardens brand-owned queries to empty
 * (.ai/rules/tests.md). The event picker is fed through Platform's
 * `ConsoleEventSources` because this module keeps no event read model
 * (ADR-0004) — `competitionConsoleEvent()` stands in for whichever module
 * owns events.
 */
it('403s the competition console without the view capability', function (): void {
    [, $admin] = competitionOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions')
        ->assertForbidden();
});

it('lists competitions with status, the field against the limit, and the next move', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $discipline = Discipline::factory()->create(['name' => 'Rocket Cars']);

    $competition = Competition::factory()
        ->forEvent($eventId)
        ->status(CompetitionStatus::Published)
        ->create([
            'name' => 'Main Cup',
            'slug' => 'main-cup',
            'discipline_id' => $discipline->getKey(),
            'max_entrants' => 16,
        ]);

    Stage::factory()->format('double_elimination')->create(['competition_id' => $competition->getKey()]);

    Entrant::factory()->count(2)->create([
        'competition_id' => $competition->getKey(),
        'state' => EntrantState::Registered,
    ]);
    // Holds a slot against the limit until it is filled or declined (§5.4).
    Entrant::factory()->create([
        'competition_id' => $competition->getKey(),
        'state' => EntrantState::Incomplete,
    ]);

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/Index')
            ->has('competitions.data', 1)
            ->where('competitions.data.0.name', 'Main Cup')
            ->where('competitions.data.0.status', 'published')
            ->where('competitions.data.0.eventName', 'SXLan 2027')
            ->where('competitions.data.0.disciplineName', 'Rocket Cars')
            ->where('competitions.data.0.stageFormat', 'double_elimination')
            ->where('competitions.data.0.entrants', 3)
            ->where('competitions.data.0.maxEntrants', 16)
            ->where('competitions.data.0.nextStatus', 'signup_closed')
            ->where('competitions.data.0.nextLabel', 'Close signup'));
});

it('lets a brand user pick another event of their brand or clear the event filter', function (): void {
    // #163/#370: the brand lock for a brand user covers the brand filter only;
    // the event filter stays theirs to change inside the active brand.
    $brand = $this->withBrand();
    $selected = competitionConsoleEvent($brand, 'SXLan 2027');
    $other = competitionConsoleEvent($brand, 'SXLan 2028');
    competitionOperator();

    Competition::factory()->forEvent($selected)->create(['name' => 'Cup 2027', 'slug' => 'cup-2027']);
    Competition::factory()->forEvent($other)->create(['name' => 'Cup 2028', 'slug' => 'cup-2028']);

    $user = brandConsoleUser($brand, ['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($user)->withSession([
        ConsoleSelection::SESSION_BRAND => $brand->getKey(),
        ConsoleSelection::SESSION_EVENT => $selected,
    ]);

    $this->get('http://admin.tournaments.test/admin/competitions')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.event', $selected)
            ->count('competitions.data', 1)
            ->where('competitions.data.0.name', 'Cup 2027'));

    $this->get("http://admin.tournaments.test/admin/competitions?event={$other}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.event', $other)
            ->count('competitions.data', 1)
            ->where('competitions.data.0.name', 'Cup 2028'));

    $this->get('http://admin.tournaments.test/admin/competitions?event=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', $brand->getKey())
            ->where('filters.event', null)
            ->count('competitions.data', 2));
});

it('creates a competition as a draft together with its first stage', function (): void {
    // Design §7.1: the format lives on the stage, so the form creates both.
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $discipline = Discipline::factory()->create();

    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competitions', competitionAdminPayload(
            $eventId,
            (string) $discipline->getKey(),
            ['brand_id' => $brand->getKey(), 'stageFormat' => 'round_robin', 'startsAt' => '2027-06-16T18:00:00+02:00'],
        ))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $competition = Competition::withoutBrandScope()->where('slug', 'main-cup')->sole();
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();

    expect($competition->brand_id)->toBe($brand->getKey())
        ->and($competition->status)->toBe(CompetitionStatus::Draft)
        ->and($competition->published_at)->toBeNull()
        ->and($competition->max_entrants)->toBe(16)
        ->and($competition->check_in_mode)->toBe(CheckInMode::None)
        ->and($competition->result_submission_mode)->toBe(ResultSubmissionMode::DeskOnly)
        ->and($competition->proof_policy)->toBe(ProofPolicy::None)
        // Anchored to UTC before it reached the column (.ai/rules/js.md).
        ->and($competition->starts_at?->toIso8601String())->toBe('2027-06-16T16:00:00+00:00')
        ->and($stage->brand_id)->toBe($brand->getKey())
        ->and($stage->format)->toBe('round_robin')
        ->and($stage->sequence)->toBe(1);
});

it('refuses an event the console does not know and a format nothing is registered for', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $discipline = Discipline::factory()->create();

    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competitions', competitionAdminPayload(
            (string) Str::ulid(),
            (string) $discipline->getKey(),
            ['brand_id' => $brand->getKey()],
        ))
        ->assertSessionHasErrors('eventId');

    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competitions', competitionAdminPayload(
            $eventId,
            (string) $discipline->getKey(),
            ['brand_id' => $brand->getKey(), 'stageFormat' => 'best_of_vibes'],
        ))
        ->assertSessionHasErrors('stageFormat');

    expect(Competition::withoutBrandScope()->where('slug', 'main-cup')->exists())->toBeFalse();
});

it('saves the editor and announces a moved start to the programme', function (): void {
    // Agenda's programme projects `CompetitionRescheduled` (timetable design
    // §4) — but only for a competition the world has heard of.
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()
        ->forEvent($eventId)
        ->status(CompetitionStatus::Published)
        ->create([
            'name' => 'Main Cup',
            'slug' => 'main-cup',
            'discipline_id' => $discipline->getKey(),
            'starts_at' => now()->addWeek(),
        ]);
    Stage::factory()->create(['competition_id' => $competition->getKey()]);

    Event::fake([CompetitionRescheduled::class]);

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->getKey(), competitionAdminPayload(
            $eventId,
            (string) $discipline->getKey(),
            [
                'name' => 'Main Cup 2027',
                'rules' => 'Best of three.',
                'startsAt' => '2027-06-16T18:00:00+02:00',
                'checkInMode' => 'desk',
                'resultSubmissionMode' => 'participants',
                'proofPolicy' => 'required',
            ],
        ))
        ->assertSessionHasNoErrors()
        ->assertRedirect('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/edit');

    expect($competition->refresh()->name)->toBe('Main Cup 2027')
        ->and($competition->rules)->toBe('Best of three.')
        ->and($competition->check_in_mode)->toBe(CheckInMode::Desk)
        ->and($competition->result_submission_mode)->toBe(ResultSubmissionMode::Participants)
        ->and($competition->proof_policy)->toBe(ProofPolicy::Required)
        ->and($competition->starts_at?->toIso8601String())->toBe('2027-06-16T16:00:00+00:00')
        // The lifecycle is not a form field.
        ->and($competition->status)->toBe(CompetitionStatus::Published);

    Event::assertDispatched(CompetitionRescheduled::class, fn (CompetitionRescheduled $e): bool => $e->competitionId === $competition->id
        && $e->startsAt === '2027-06-16T16:00:00+00:00');
});

it('rewrites the first stage\'s untouched plan onto the new format\'s defaults when its format changes', function (): void {
    // Ruling 5 (final review I5): the plan row still holds Swiss's flat
    // defaults; switching to single elimination without touching the plan
    // must not leave it running Swiss's numbers under a different format.
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()
        ->forEvent($eventId)
        ->status(CompetitionStatus::Published)
        ->create(['discipline_id' => $discipline->getKey()]);
    $stage = Stage::factory()->format('swiss')->create(['competition_id' => $competition->getKey()]);
    $plan = app(EnsureStagePlan::class)->handle($stage);

    expect([$plan->turnaround_minutes, $plan->reserve_minutes])->toBe([50, 10]);

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->getKey(), competitionAdminPayload(
            $eventId,
            (string) $discipline->getKey(),
            ['stageFormat' => 'single_elimination'],
        ))
        ->assertSessionHasNoErrors();

    expect($plan->refresh()->turnaround_minutes)->toBe(45)
        ->and($plan->reserve_minutes)->toBe(10);
});

it('leaves an organizer-edited plan alone when the first stage\'s format changes', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()
        ->forEvent($eventId)
        ->status(CompetitionStatus::Published)
        ->create(['discipline_id' => $discipline->getKey()]);
    $stage = Stage::factory()->format('swiss')->create(['competition_id' => $competition->getKey()]);
    $plan = app(EnsureStagePlan::class)->handle($stage);
    $plan->forceFill(['turnaround_minutes' => 99])->save();

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->getKey(), competitionAdminPayload(
            $eventId,
            (string) $discipline->getKey(),
            ['stageFormat' => 'single_elimination'],
        ))
        ->assertSessionHasNoErrors();

    expect($plan->refresh()->turnaround_minutes)->toBe(99);
});

it('moves the lifecycle through one endpoint and refuses an illegal move', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $competition = Competition::factory()
        ->forEvent($eventId)
        ->status(CompetitionStatus::Draft)
        ->create(['slug' => 'main-cup']);

    Event::fake([CompetitionPublished::class]);

    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/transition', [
            'status' => 'published',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($competition->refresh()->status)->toBe(CompetitionStatus::Published);
    Event::assertDispatched(CompetitionPublished::class);

    // Published → Running is not an arrow (§4): signup has to be closed
    // first, and the field has to have a drawn bracket.
    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/transition', [
            'status' => 'running',
        ])
        ->assertSessionHasErrors('status');

    expect($competition->refresh()->status)->toBe(CompetitionStatus::Published);
});

it('403s the lifecycle endpoint without the manage capability', function (): void {
    $brand = $this->withBrand();
    competitionConsoleEvent($brand);
    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $competition = Competition::factory()->status(CompetitionStatus::Draft)->create();

    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/transition', [
            'status' => 'published',
        ])
        ->assertForbidden();

    expect($competition->refresh()->status)->toBe(CompetitionStatus::Draft);
});

it('renders the create and edit pages with the Data object and the arrows out of the state', function (): void {
    // A page added this session needs `npm run build` first (.ai/rules/tests.md).
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $discipline = Discipline::factory()->create(['name' => 'Rocket Cars']);
    $competition = Competition::factory()
        ->forEvent($eventId)
        ->status(CompetitionStatus::SignupClosed)
        ->create([
            'name' => 'Main Cup',
            'slug' => 'main-cup',
            'discipline_id' => $discipline->getKey(),
        ]);
    Stage::factory()->format('swiss')->create(['competition_id' => $competition->getKey()]);

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/create')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/Create')
            ->has('events', 1)
            ->has('disciplines', 1));

    // A request boundary. Inertia keeps the server-rendered body in a
    // `scoped()` `SsrState` that answers once per request, and a test's
    // requests share one container: without this the edit page would be
    // served the create page's SSR body wherever an SSR process is up (CI),
    // and pass wherever none is (locally) — .ai/rules/tests.md.
    $this->app->forgetScopedInstances();

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/edit')
        ->assertOk()
        ->assertSee('Main Cup')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/Edit')
            ->where('competition.id', (string) $competition->getKey())
            ->where('competition.stageFormat', 'swiss')
            ->where('competition.status', 'signup_closed')
            ->where('competition.stageGenerated', false)
            ->where('transitions', [
                ['status' => 'published', 'label' => 'Reopen signup'],
                ['status' => 'running', 'label' => 'Start'],
                ['status' => 'cancelled', 'label' => 'Cancel competition'],
            ]));
});

it('contributes three admin navigation entries gated by the Query of their page', function (): void {
    // Admin-area entries gate on their Query's capability (ADR-0015 step 4,
    // §5.3) and on the module being on for the console's brands (#420) —
    // `NavigationRegistry`.
    $entries = app(NavigationRegistry::class)->all()
        ->filter(fn (NavigationItem $item): bool => $item->module === 'competition' && $item->area === NavigationItem::AREA_ADMIN)
        ->values();

    expect($entries)->toHaveCount(3)
        ->and($entries[0]->label)->toBe('Competitions')
        ->and($entries[0]->url)->toBe('/admin/competitions')
        ->and($entries[0]->query)->toBe(CompetitionsAdminQuery::class)
        ->and($entries[1]->label)->toBe('Competition board')
        ->and($entries[1]->url)->toBe('/admin/competitions/board')
        ->and($entries[1]->query)->toBe(CompetitionsAdminQuery::class)
        ->and($entries[2]->label)->toBe('Disciplines')
        ->and($entries[2]->url)->toBe('/admin/disciplines')
        ->and($entries[2]->query)->toBe(DisciplinesAdminQuery::class);
});

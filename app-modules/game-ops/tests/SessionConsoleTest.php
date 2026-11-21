<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\GameOps\Servers\TemplateInfo;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The desk's sessions console (spec §11, D-GOP-15). Every write goes
 * through the dispatcher; a live session's server is released only on a
 * confirmed request (the reclaim rule, spec §4.5); nothing secret reaches
 * the page, the flash or the old input.
 *
 * Helper names prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    [$this->operator, $this->desk] = gameOpsConsole($this->brand, [
        'platform.access-admin', 'game-ops.view-sessions', 'game-ops.operate-sessions',
    ]);
    $this->admin = "http://{$this->operator->admin_host}/admin";
    $this->game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    $this->mode = GameMode::factory()->create(['game_id' => $this->game->getKey(), 'name' => '5v5', 'key' => '5v5']);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function gameOpsConsoleSession(object $test, array $attributes = []): MatchSession
{
    $member = fn (): string => (string) Str::ulid();

    return MatchSession::factory()->create([
        'game_id' => $test->game->getKey(),
        'game_mode_id' => $test->mode->getKey(),
        'state' => MatchSessionState::Waiting,
        'scheduled_at' => now()->addMinutes(30),
        'best_of' => 1,
        'map_pool' => ['de_mirage', 'de_inferno', 'de_nuke'],
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Rocket', 'member_user_ids' => [$member(), $member()]],
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Aqua', 'member_user_ids' => [$member(), $member()]],
        ],
        ...$attributes,
    ]);
}

it('lists the brand\'s sessions with their current server', function (): void {
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Live, 'live_at' => now()]);
    Deployment::factory()->create([
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 1,
        'lease_id' => 'lease-d74377905d39a64b',
        'state' => DeploymentState::InUse,
        'host' => '10.99.142.111',
        'port' => 27015,
        'expires_at' => now()->addHours(2),
    ]);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions?brand={$this->brand->getKey()}&event=all")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/game-ops/sessions/Index')
            ->where('sessions.data.0.label', 'Team Rocket vs Team Aqua')
            ->where('sessions.data.0.gameLabel', 'Counter-Strike 2 · 5v5')
            ->where('sessions.data.0.state', 'live')
            ->where('sessions.data.0.provider', 'spawnpoint')
            ->where('sessions.data.0.endpoint', '10.99.142.111:27015'));
});

it('filters by state and searches team names', function (): void {
    gameOpsConsoleSession($this, ['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ProvisioningFailed]);
    gameOpsConsoleSession($this, ['sides' => [
        ['entrant_id' => (string) Str::ulid(), 'name' => 'Ninjas', 'member_user_ids' => []],
        ['entrant_id' => (string) Str::ulid(), 'name' => 'Pyjamas', 'member_user_ids' => []],
    ]]);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions?brand={$this->brand->getKey()}&event=all&state=failed")
        ->assertInertia(fn ($page) => $page
            ->has('sessions.data', 1)
            ->where('sessions.data.0.failureReason', 'provisioning_failed'));

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions?brand={$this->brand->getKey()}&event=all&search=pyjama")
        ->assertInertia(fn ($page) => $page
            ->has('sessions.data', 1)
            ->where('sessions.data.0.label', 'Ninjas vs Pyjamas'));
});

it('shows a session with Steam coverage, its deployments and what the desk may do', function (): void {
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::MissingGameAccounts]);
    $linked = $session->sides[0]['member_user_ids'][0];
    PlayerGameAccount::factory()->create(['user_id' => $linked, 'provider' => 'steam', 'provider_user_id' => '76561198000000001']);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/game-ops/sessions/Show')
            ->where('session.sides.0.members', 2)
            ->where('session.sides.0.linked', 1)
            ->where('session.sides.1.linked', 0)
            ->where('can.retry', true)
            ->where('can.configureAnyway', true)
            ->where('can.start', false)
            ->where('can.release', false)
            ->where('can.abandon', true));
});

it('starts a waiting session\'s server through the dispatcher', function (): void {
    $provider = gameOpsFakeProvider();
    gameOpsFakeHandler();
    spawnpointConnection($this->brand);
    $session = gameOpsConsoleSession($this);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/start")
        ->assertRedirect("{$this->admin}/game-ops/sessions/{$session->getKey()}");

    expect(Deployment::withoutBrandScope()->where('match_session_id', $session->getKey())->count())->toBe(1)
        ->and($provider->acquired)->toHaveCount(1)
        ->and($session->refresh()->state)->not->toBe(MatchSessionState::Waiting);
});

it('refuses an action the session\'s state does not allow, with a toast instead of a 500', function (): void {
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Ended, 'ended_at' => now()]);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/retry")
        ->assertRedirect("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect($session->refresh()->state)->toBe(MatchSessionState::Ended);
});

it('attaches a manual server and never flashes or renders its passwords', function (): void {
    gameOpsFakeProvider();
    gameOpsFakeHandler();
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ProvisioningFailed]);

    $this->actingAs($this->desk)
        ->from("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", [
            'host' => '10.99.1.5', 'port' => 'not-a-port', 'rconPassword' => 'hunter2-rcon-secret', 'serverPassword' => 'join-me-secret',
        ])
        ->assertSessionHasErrors('port');

    expect(session()->getOldInput())->not->toHaveKey('rconPassword')
        ->and(session()->getOldInput())->not->toHaveKey('serverPassword');

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", [
        'host' => '10.99.1.5', 'port' => 27015, 'rconPassword' => 'hunter2-rcon-secret', 'serverPassword' => 'join-me-secret',
    ])->assertRedirect();

    $manual = Deployment::withoutBrandScope()->where('match_session_id', $session->getKey())->where('provider', DeploymentProvider::Manual->value)->firstOrFail();
    expect($manual->host)->toBe('10.99.1.5');

    // Octane keeps scoped bindings between requests in one test: a second
    // full-page request would otherwise render with the first one's state.
    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertOk()
        ->assertDontSee('hunter2-rcon-secret')
        ->assertDontSee('join-me-secret');
});

it('releases a live session\'s server only when the desk confirmed it', function (): void {
    gameOpsFakeProvider();
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Live, 'live_at' => now()]);
    $deployment = Deployment::factory()->create([
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 1,
        'lease_id' => 'lease-0123456789abcdef',
        'state' => DeploymentState::InUse,
        'host' => '10.99.142.111',
        'port' => 27015,
    ]);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/release")
        ->assertSessionHasErrors('confirmed');

    expect($deployment->refresh()->state)->toBe(DeploymentState::InUse);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/release", ['confirmed' => true])
        ->assertRedirect();

    expect($deployment->refresh()->state)->toBeIn([DeploymentState::Releasing, DeploymentState::Released]);
});

it('abandons a live session only when confirmed', function (): void {
    gameOpsFakeProvider();
    gameOpsFakeHandler();
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Live, 'live_at' => now()]);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/abandon")
        ->assertSessionHasErrors('confirmed');

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/abandon", ['confirmed' => true])
        ->assertRedirect();

    expect($session->refresh()->state)->toBe(MatchSessionState::Cancelled);
});

it('lets a viewer look but not act', function (): void {
    [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);
    $session = gameOpsConsoleSession($this);

    $this->actingAs($viewer)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertInertia(fn ($page) => $page->where('can.start', false)->where('can.abandon', false));

    $this->actingAs($viewer)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/start")->assertForbidden();

    expect($session->refresh()->state)->toBe(MatchSessionState::Waiting);
});

it('answers 404 for another operator\'s session and for a brand with GameOps off', function (): void {
    $stranger = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $this->withBrand($stranger);
    $foreign = gameOpsConsoleSession($this);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$foreign->getKey()}")->assertNotFound();
    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$foreign->getKey()}/abandon", ['confirmed' => true])->assertNotFound();

    $this->withBrand($this->brand);
    $own = gameOpsConsoleSession($this);
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$own->getKey()}")->assertNotFound();
});

it('keeps a server that is on its way back out of the list\'s current server', function (): void {
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ServerLost]);
    Deployment::factory()->create([
        'match_session_id' => $session->getKey(),
        'attempt' => 1,
        'state' => DeploymentState::Releasing,
        'host' => '10.99.142.111',
        'port' => 27015,
    ]);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions?brand={$this->brand->getKey()}&event=all")
        ->assertInertia(fn ($page) => $page
            ->where('sessions.data.0.endpoint', null)
            ->where('sessions.data.0.provider', null));
});

it('shows when the server\'s time ends, and warns once the lease has reached the template\'s longest', function (): void {
    $provider = gameOpsFakeProvider();
    $provider->setTemplates([new TemplateInfo('cs2-competitive', 'cs2', 'manual', 'cs2-12345678', 2, 7200, 7200)]);
    spawnpointConnection($this->brand);
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Live, 'live_at' => now()]);
    $deployment = Deployment::factory()->inUse()->create([
        'match_session_id' => $session->getKey(),
        'allocated_at' => now()->subHour(),
        'expires_at' => now()->subHour()->addSeconds(7200),
    ]);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertInertia(fn ($page) => $page
            ->where('session.serverEndsAt', $deployment->expires_at->toIso8601String())
            ->where('session.serverTimeCapped', true));

    // A lease shorter than the template's maximum can still be renewed.
    $deployment->forceFill(['expires_at' => now()->subHour()->addSeconds(3600)])->save();
    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertInertia(fn ($page) => $page
            ->where('session.serverTimeCapped', false));
});

it('shows no server time for a session without a server and no warning when Spawnpoint does not answer', function (): void {
    gameOpsFakeProvider();
    $session = gameOpsConsoleSession($this);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertInertia(fn ($page) => $page
            ->where('session.serverEndsAt', null)
            ->where('session.serverTimeCapped', false));
});

it('asks a failing Spawnpoint for its templates once, not on every poll of the session page', function (): void {
    spawnpointConnection($this->brand);
    Http::fake([
        'idp.example.test/*' => spawnpointFakeAuthentik(),
        '*/v1/templates' => spawnpointProblemResponse(503, 'unavailable', 'Service Unavailable'),
    ]);
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Live, 'live_at' => now()]);
    Deployment::factory()->inUse()->create(['match_session_id' => $session->getKey()]);
    $templateCalls = fn (): int => Http::recorded(fn ($request): bool => str_contains($request->url(), '/v1/templates'))->count();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertInertia(fn ($page) => $page->where('session.serverTimeCapped', false));
    $afterFirst = $templateCalls();
    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertInertia(fn ($page) => $page->where('session.serverTimeCapped', false));

    expect($afterFirst)->toBeGreaterThan(0)
        ->and($templateCalls())->toBe($afterFirst);
});

it('tells the desk that a waiting session is too late for the automatic start, and still offers the start button (#424)', function (): void {
    $late = gameOpsConsoleSession($this, ['scheduled_at' => now()->subMinutes(90), 'updated_at' => now()->subMinutes(90)]);
    $recent = gameOpsConsoleSession($this, ['scheduled_at' => now()->subMinutes(20)]);
    $live = gameOpsConsoleSession($this, ['state' => MatchSessionState::Live, 'live_at' => now(), 'scheduled_at' => now()->subMinutes(90)]);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$late->getKey()}")
        ->assertInertia(fn ($page) => $page
            ->where('session.tooLateForAutomaticStart', true)
            ->where('can.start', true));
    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$recent->getKey()}")
        ->assertInertia(fn ($page) => $page->where('session.tooLateForAutomaticStart', false));
    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$live->getKey()}")
        ->assertInertia(fn ($page) => $page->where('session.tooLateForAutomaticStart', false));
});

it('shows the score of a result that arrived after the session had failed, so the desk can enter it (RUN-05)', function (): void {
    $session = gameOpsConsoleSession($this, ['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::HandlerLost]);
    [$a, $b] = array_column($session->sides, 'entrant_id');
    $session->forceFill(['result' => ['late_reports' => [
        ['kind' => 'map_end', 'scores' => [], 'winnerEntrantId' => null, 'maps' => [], 'occurredAt' => '2026-11-20T19:30:00.000000+00:00', 'chat' => null],
        ['kind' => 'match_end', 'scores' => [$a => 2, $b => 1], 'winnerEntrantId' => $a, 'maps' => [], 'occurredAt' => '2026-11-20T19:42:10.000000+00:00', 'chat' => null],
    ]]])->save();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('session.lateReports', 2)
            ->where('session.lateResults', [['scores' => [$a => 2, $b => 1], 'winnerEntrantId' => $a, 'occurredAt' => '2026-11-20T19:42:10+00:00']]));
});

it('opens the session of a Competition match the desk badge links to, and lists nothing for an unknown match (C4)', function (): void {
    $session = gameOpsConsoleSession($this);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions?match={$session->competition_match_id}")
        ->assertRedirect(route('admin.game-ops.sessions.show', ['session' => $session->getKey()]));
    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions?match=".Str::ulid())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('sessions.data', 0));
});

it('links a session and its row in the list to the match on the tournament desk (#818)', function (): void {
    $session = gameOpsConsoleSession($this);
    $desk = '/admin/competitions/'.$session->competition_id.'/desk?match='.$session->competition_match_id;

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('session.deskUrl', $desk));

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions?brand={$this->brand->getKey()}&event=all")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('sessions.data.0.deskUrl', $desk));
});

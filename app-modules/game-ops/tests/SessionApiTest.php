<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * The desk's sessions through the token API (#751): the console's list, page
 * and six buttons over the same Queries and Actions. A button never talks to
 * the provider in the request, so its jobs are faked and the tests read rows.
 * Helper names are prefixed `sessionApi`.
 */
const SESSION_API_RCON = 'planted-rcon-91ab04';
const SESSION_API_JOIN = 'planted-join-5d77c2';

/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand}
 */
function sessionApiWorld(?array $permissions = null): array
{
    [$operator, , $secret] = apiTokenFor($permissions ?? ['game-ops.view-sessions', 'game-ops.operate-sessions', 'game-ops.manage-servers']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('game-ops', $brand);
    Queue::fake();

    return ['secret' => $secret, 'brand' => $brand];
}

/** @param  array<string, mixed>  $attributes */
function sessionApiSession(array $attributes = []): MatchSession
{
    $game = Game::factory()->create();
    $mode = GameMode::factory()->create(['game_id' => $game->getKey()]);
    $member = fn (): string => (string) Str::ulid();

    return MatchSession::factory()->create([
        'game_id' => $game->getKey(),
        'game_mode_id' => $mode->getKey(),
        'scheduled_at' => now()->addMinutes(30),
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Rocket', 'member_user_ids' => [$member()]],
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Aqua', 'member_user_ids' => [$member()]],
        ],
        ...$attributes,
    ]);
}

/** @return list<string> */
function sessionApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'game-ops.session-%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

function sessionApiAuditHolds(string $needle): bool
{
    return DB::table('audit_log_entries')->get()->contains(fn (object $row): bool => str_contains(json_encode($row, JSON_THROW_ON_ERROR), $needle));
}

it('lists the brand\'s sessions newest first with a state filter and reads one with the buttons open to the caller', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sessionApiWorld();
    $headers = apiHeaders($secret);
    $waiting = sessionApiSession(['scheduled_at' => now()->addHour()]);
    $failed = sessionApiSession(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::MissingGameAccounts, 'scheduled_at' => now()->addHours(2)]);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('game-ops', $other);
    sessionApiSession();
    app(BrandContext::class)->set($brand);

    $this->getJson(apiUrl('brands/sxlan/sessions'), $headers)->assertOk()
        ->assertJsonPath('meta.count', 2)->assertJsonPath('data.0.id', $failed->getKey())->assertJsonPath('data.1.label', 'Team Rocket vs Team Aqua');
    $this->getJson(apiUrl('brands/sxlan/sessions?state=waiting'), $headers)->assertOk()
        ->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $waiting->getKey());

    $this->getJson(apiUrl("brands/sxlan/sessions/{$waiting->getKey()}"), $headers)->assertOk()
        ->assertJsonPath('data.state', 'waiting')
        ->assertJsonPath('data.actions.start', true)->assertJsonPath('data.actions.retry', false)->assertJsonPath('data.actions.manualServer', true)
        ->assertJsonPath('data.actions.release', false)->assertJsonPath('data.actions.abandon', true);
    $this->getJson(apiUrl("brands/sxlan/sessions/{$failed->getKey()}"), $headers)->assertOk()
        ->assertJsonPath('data.failureReason', 'missing_game_accounts')
        ->assertJsonPath('data.actions.retry', true)->assertJsonPath('data.actions.configureAnyway', true)->assertJsonPath('data.actions.start', false);
});

it('offers only the buttons the caller\'s capability allows', function (): void {
    ['secret' => $secret] = sessionApiWorld(['game-ops.view-sessions']);
    $session = sessionApiSession();

    $this->getJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}"), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.actions', ['start' => false, 'retry' => false, 'manualServer' => false, 'configureAnyway' => false, 'release' => false, 'abandon' => false]);
});

it('never shows the provider\'s or the handler\'s own words, or a manual server\'s passwords', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $session = sessionApiSession(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ProvisioningFailed, 'failure_detail' => 'Spawnpoint said: token tok-leak-1234']);
    Deployment::factory()->manual()->create(['match_session_id' => $session->getKey(), 'state' => DeploymentState::Failed, 'failure_detail' => 'upstream body tok-leak-5678']);

    $body = $this->getJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}"), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.deployments.0.rconPasswordSet', true)->assertJsonPath('data.deployments.0.serverPasswordSet', true)
        ->getContent();
    $list = $this->getJson(apiUrl('brands/sxlan/sessions'), apiHeaders($secret))->assertOk()->getContent();

    expect($body)->not->toContain('tok-leak')->not->toContain('manual-rcon-secret')->not->toContain('failureDetail')
        ->and($list)->not->toContain('tok-leak');
});

it('starts a server for a waiting session once, audits the token and answers 409 for a second press', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $session = sessionApiSession();
    $path = "brands/sxlan/sessions/{$session->getKey()}:start";

    $this->postJson(apiUrl($path), [], apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.state', 'provisioning')->assertJsonPath('data.deployments.0.state', 'requested')->assertJsonPath('data.actions.start', false);
    $this->postJson(apiUrl($path), [], apiHeaders($secret))->assertStatus(409)->assertJsonPath('code', 'http_409');

    Queue::assertPushed(RequestLease::class, 1);
    $entry = DB::table('audit_log_entries')->where('action', 'game-ops.session-server-requested')->sole();
    expect(Deployment::withoutGlobalScopes()->where('match_session_id', $session->getKey())->count())->toBe(1)
        ->and($entry->subject_id)->toBe($session->getKey())->and($entry->actor_type)->toBe('api_token');
});

it('retries a failed session with the next attempt, asks for one server and audits only the retry', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $session = sessionApiSession(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ServerLost, 'attempt' => 1]);
    Deployment::factory()->ready()->create(['match_session_id' => $session->getKey(), 'attempt' => 1]);
    $path = "brands/sxlan/sessions/{$session->getKey()}:retry";

    $this->postJson(apiUrl($path), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.state', 'provisioning')->assertJsonPath('data.attempt', 3 - 1 + 0);
    $this->postJson(apiUrl($path), [], apiHeaders($secret))->assertStatus(409);

    Queue::assertPushed(RequestLease::class, 1);
    expect(sessionApiAudited())->toBe(['game-ops.session-retried'])
        ->and(Deployment::withoutGlobalScopes()->where('match_session_id', $session->getKey())->where('state', DeploymentState::Requested)->count())->toBe(1);
});

it('attaches a typed manual server, keeps its passwords out of every answer, error and audit entry', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $session = sessionApiSession();
    $path = "brands/sxlan/sessions/{$session->getKey()}:manual-server";

    $bad = $this->postJson(apiUrl($path), ['host' => 'bad host', 'port' => 99999, 'rconPassword' => SESSION_API_RCON, 'serverPassword' => str_repeat('y', 300).SESSION_API_JOIN], apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['host', 'port', 'serverPassword']);
    $missing = $this->postJson(apiUrl($path), ['host' => '10.1.1.1', 'port' => 27015], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('rconPassword');
    expect(sessionApiAudited())->toBe([])->and($session->fresh()->state)->toBe(MatchSessionState::Waiting);

    $ok = $this->postJson(apiUrl($path), ['host' => '10.1.1.1', 'port' => 27015, 'rconPassword' => SESSION_API_RCON, 'serverPassword' => SESSION_API_JOIN], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.state', 'configuring')
        ->assertJsonPath('data.deployments.0.provider', 'manual')->assertJsonPath('data.deployments.0.endpoint', '10.1.1.1:27015')
        ->assertJsonPath('data.deployments.0.rconPasswordSet', true)->assertJsonPath('data.deployments.0.serverPasswordSet', true);
    $read = $this->getJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}"), apiHeaders($secret))->assertOk();

    foreach ([$bad, $missing, $ok, $read] as $response) {
        expect($response->getContent())->not->toContain(SESSION_API_RCON)->not->toContain(SESSION_API_JOIN);
    }

    Queue::assertPushed(ConfigureMatch::class);
    expect(sessionApiAudited())->toBe(['game-ops.session-manual-server-attached'])
        ->and(sessionApiAuditHolds(SESSION_API_RCON))->toBeFalse()->and(sessionApiAuditHolds(SESSION_API_JOIN))->toBeFalse()
        ->and(Deployment::withoutGlobalScopes()->where('match_session_id', $session->getKey())->sole()->manual_secrets['rcon_password'])->toBe(SESSION_API_RCON);
});

it('attaches a catalogue server by id without any password travelling, and refuses a disabled or foreign one', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sessionApiWorld();
    $session = sessionApiSession();
    $server = StaticServer::factory()->create(['secrets' => ['rcon_password' => SESSION_API_RCON, 'server_password' => SESSION_API_JOIN]]);
    $off = StaticServer::factory()->disabled()->create();
    $path = "brands/sxlan/sessions/{$session->getKey()}:manual-server";

    $this->postJson(apiUrl($path), ['staticServerId' => $off->getKey()], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('staticServerId');
    $this->postJson(apiUrl($path), ['staticServerId' => 'not-a-ulid'], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('staticServerId');

    $ok = $this->postJson(apiUrl($path), ['staticServerId' => $server->getKey()], apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.deployments.0.endpoint', '10.99.1.5:27015')->assertJsonPath('data.deployments.0.rconPasswordSet', true);

    expect($ok->getContent())->not->toContain(SESSION_API_RCON)->not->toContain(SESSION_API_JOIN)
        ->and(sessionApiAuditHolds(SESSION_API_RCON))->toBeFalse()
        ->and(Deployment::withoutGlobalScopes()->where('match_session_id', $session->getKey())->sole()->static_server_id)->toBe($server->getKey())
        ->and($brand->getKey())->not->toBeNull();
});

it('configures anyway only a session that failed on missing Steam accounts', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $headers = apiHeaders($secret);
    $wrong = sessionApiSession(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ServerLost]);
    $session = sessionApiSession(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::MissingGameAccounts]);
    Deployment::factory()->ready()->create(['match_session_id' => $session->getKey()]);

    $this->postJson(apiUrl("brands/sxlan/sessions/{$wrong->getKey()}:configure-anyway"), [], $headers)->assertStatus(409);
    $this->postJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}:configure-anyway"), [], $headers)->assertOk()->assertJsonPath('data.state', 'configuring');

    Queue::assertPushed(ConfigureMatch::class, 1);
    expect(sessionApiAudited())->toBe(['game-ops.session-configured-anyway']);
});

it('releases a server, failing the session as server_lost, and wants a confirmation while it is live', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $headers = apiHeaders($secret);
    $session = sessionApiSession(['state' => MatchSessionState::Provisioning]);
    Deployment::factory()->manual()->create(['match_session_id' => $session->getKey()]);
    $live = sessionApiSession(['state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-1', 'live_at' => now()]);
    Deployment::factory()->inUse()->create(['match_session_id' => $live->getKey()]);

    $this->postJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}:release"), [], $headers)->assertOk()
        ->assertJsonPath('data.state', 'failed')->assertJsonPath('data.failureReason', 'server_lost')->assertJsonPath('data.actions.release', false);
    $this->postJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}:release"), [], $headers)->assertStatus(409);

    $this->postJson(apiUrl("brands/sxlan/sessions/{$live->getKey()}:release"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('confirmed');
    expect($live->fresh()->state)->toBe(MatchSessionState::Live);
    $this->postJson(apiUrl("brands/sxlan/sessions/{$live->getKey()}:release"), ['confirmed' => true], $headers)->assertOk()->assertJsonPath('data.state', 'failed');

    expect(sessionApiAudited())->toBe(['game-ops.session-server-released', 'game-ops.session-server-released']);
});

it('abandons a session the way the console does, announcing the close to Competition, and wants a confirmation while it is live', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $headers = apiHeaders($secret);
    $session = sessionApiSession();
    $live = sessionApiSession(['state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-2', 'live_at' => now()]);
    Event::fake([MatchSessionClosed::class]);

    $this->postJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}:abandon"), [], $headers)->assertOk()->assertJsonPath('data.state', 'cancelled');
    $this->postJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}:abandon"), [], $headers)->assertStatus(409);
    $this->postJson(apiUrl("brands/sxlan/sessions/{$live->getKey()}:abandon"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('confirmed');
    $this->postJson(apiUrl("brands/sxlan/sessions/{$live->getKey()}:abandon"), ['confirmed' => true], $headers)->assertOk();

    Event::assertDispatched(MatchSessionClosed::class, fn (MatchSessionClosed $event): bool => $event->matchSessionId === $session->getKey() && $event->reason === MatchSessionClosed::ABANDONED);
    Event::assertDispatchedTimes(MatchSessionClosed::class, 2);
    expect(sessionApiAudited())->toBe(['game-ops.session-abandoned', 'game-ops.session-abandoned']);
});

it('shows a lost provider answer as a failed session, never as an error of the call or the provider\'s text', function (): void {
    ['secret' => $secret] = sessionApiWorld();
    $session = sessionApiSession();
    $this->postJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}:start"), [], apiHeaders($secret))->assertOk();
    $deployment = Deployment::withoutGlobalScopes()->where('match_session_id', $session->getKey())->sole();

    // The queued request timed out for every try: the job's `failed()` runs.
    (new RequestLease($deployment->getKey()))->failed(new ProviderUnavailable('cURL error 28 for https://spawnpoint.internal/v1/leases token=tok-leak-9999'));

    $body = $this->getJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}"), apiHeaders($secret))->assertOk()->getContent();
    $deployment->refresh();

    expect($body)->not->toContain('tok-leak-9999')->not->toContain('cURL')->not->toContain('spawnpoint.internal')
        ->and($deployment->lease_id)->not->toBeNull();
});

it('refuses each button without operate-sessions, whatever the session\'s state', function (): void {
    ['secret' => $secret] = sessionApiWorld(['game-ops.view-sessions']);
    $headers = apiHeaders($secret);
    $session = sessionApiSession();
    $path = "brands/sxlan/sessions/{$session->getKey()}";

    foreach (['start', 'retry', 'manual-server', 'configure-anyway', 'release', 'abandon'] as $button) {
        $this->postJson(apiUrl("{$path}:{$button}"), ['staticServerId' => (string) Str::ulid()], $headers)->assertForbidden();
    }

    expect($session->fresh()->state)->toBe(MatchSessionState::Waiting)->and(sessionApiAudited())->toBe([]);
    Queue::assertNothingPushed();
});

it('refuses the reads without view-sessions', function (): void {
    ['secret' => $secret] = sessionApiWorld(['game-ops.operate-sessions']);
    $session = sessionApiSession();

    $this->getJson(apiUrl('brands/sxlan/sessions'), apiHeaders($secret))->assertForbidden();
    $this->getJson(apiUrl("brands/sxlan/sessions/{$session->getKey()}"), apiHeaders($secret))->assertForbidden();
});

it('cannot reach another brand\'s session, answers 403 for a brand with GameOps off and does not support a dry run of a button', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sessionApiWorld();
    $headers = apiHeaders($secret);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('game-ops', $other);
    $foreign = sessionApiSession();
    app(BrandContext::class)->set($brand);

    $this->getJson(apiUrl("brands/sxlan/sessions/{$foreign->getKey()}"), $headers)->assertNotFound();
    foreach (['start', 'retry', 'manual-server', 'configure-anyway', 'release', 'abandon'] as $button) {
        $this->postJson(apiUrl("brands/sxlan/sessions/{$foreign->getKey()}:{$button}"), ['staticServerId' => (string) Str::ulid()], $headers)->assertNotFound();
    }
    expect($foreign->fresh()->state)->toBe(MatchSessionState::Waiting);

    Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'off']);
    $this->getJson(apiUrl('brands/off/sessions'), $headers)->assertForbidden();
    $this->postJson(apiUrl('brands/off/sessions/'.Str::ulid().':start'), [], $headers)->assertForbidden();

    $own = sessionApiSession();
    $this->postJson(apiUrl("brands/sxlan/sessions/{$own->getKey()}:start?dryRun=true"), [], $headers)->assertStatus(400)->assertJsonPath('code', 'dry_run_unsupported');
    expect($own->fresh()->state)->toBe(MatchSessionState::Waiting);
    Queue::assertNothingPushed();
});

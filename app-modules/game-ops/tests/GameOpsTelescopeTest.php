<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Konventix\Community\Events\MatchRoomMessagePosted;
use Konventix\Community\Models\Message;
use Konventix\GameOps\Actions\TestConnection;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Jobs\HandleHandlerWebhook;
use Konventix\GameOps\Jobs\RelayChatLine;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\Platform\Observability\UnrecordedBodies;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\ClientRequestWatcher;
use Laravel\Telescope\Watchers\EventWatcher;
use Laravel\Telescope\Watchers\JobWatcher;
use Laravel\Telescope\Watchers\QueryWatcher;
use Laravel\Telescope\Watchers\RedisWatcher;
use Laravel\Telescope\Watchers\RequestWatcher;

/**
 * Telescope on dev and staging must not keep GameOps' secrets (#114, final
 * review SEC-T). Hidden keys reach only known paths, so a list response —
 * TMT2's `GET /api/matches`, every match's RCON password — and secrets under
 * keys nobody listed slipped past them. Every GameOps provider call is marked
 * `UnrecordedBodies` and recorded without its bodies, and an event's
 * password-named properties are masked.
 *
 * `TELESCOPE_ENABLED=false` keeps the watchers off in the suite, so these
 * tests register the two that matter and record for themselves, through the
 * real watchers and the host's real filter.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);

    foreach ([ClientRequestWatcher::class, EventWatcher::class] as $watcher) {
        (new $watcher((array) config('telescope.watchers.'.$watcher)))->register(app());
    }

    Telescope::flushEntries();
    Telescope::startRecording(loadMonitoredTags: false);
});

afterEach(function (): void {
    Telescope::stopRecording();
    Telescope::flushEntries();
});

/**
 * @return list<IncomingEntry>
 */
function gameOpsTelescopeEntries(string $type): array
{
    return array_values(array_filter(Telescope::$entriesQueue, static fn (IncomingEntry $entry): bool => $entry->type === $type));
}

it('records TMT2\'s match list without its bodies, so no RCON password or TMT2 secret reaches Telescope', function (): void {
    Http::fake(['tmt2.cs2.svc.cluster.local:8080/api/matches' => Http::response([[
        'id' => 'tmt-7f3a9c',
        'logSecret' => 'tmt2-log-secret-4711',
        'tmtSecret' => 'tmt2-tmt-secret-4711',
        'gameServer' => ['ip' => '10.99.142.111', 'port' => 27015, 'rconPassword' => 'rcon-secret-4711'],
    ]], 200)]);

    gameOpsDispatch(TestConnection::class, gameOpsTmt2Connection());

    $requests = gameOpsTelescopeEntries(EntryType::CLIENT_REQUEST);
    $recorded = json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR);

    expect($requests)->toHaveCount(1)
        ->and($requests[0]->content['uri'])->toContain('/api/matches')
        ->and($requests[0]->content['response_status'])->toBe(200)
        ->and($requests[0]->content['response'])->toBe(UnrecordedBodies::OMITTED)
        ->and($requests[0]->content['payload'])->toBe(UnrecordedBodies::OMITTED)
        ->and($recorded)->not->toContain('rcon-secret-4711')
        ->and($recorded)->not->toContain('tmt2-log-secret-4711')
        ->and($recorded)->not->toContain('tmt2-tmt-secret-4711')
        ->and($recorded)->not->toContain('tmt2-test-token');
});

it('records the Authentik login and Spawnpoint\'s answer without the app password or the token', function (): void {
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => Http::response(['access_token' => 'authentik-access-4711', 'token_type' => 'Bearer', 'expires_in' => 300]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::response(['items' => [[
            'name' => 'cs2-competitive', 'game' => 'cs2', 'buildPolicy' => 'manual',
            'readyServers' => 2, 'defaultTTLSeconds' => 7200, 'maxTTLSeconds' => 21600,
        ]]]),
    ]);

    gameOpsDispatch(TestConnection::class, spawnpointConnection($this->brand));

    $requests = gameOpsTelescopeEntries(EntryType::CLIENT_REQUEST);
    $recorded = json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR);

    expect($requests)->toHaveCount(2)
        ->and(array_column(array_map(static fn (IncomingEntry $entry): array => $entry->content, $requests), 'response'))
        ->each->toBe(UnrecordedBodies::OMITTED)
        ->and($recorded)->not->toContain('app-password-secret')
        ->and($recorded)->not->toContain('authentik-access-4711');
});

it('keeps recording the bodies of calls nobody marked', function (): void {
    Http::fake(['status.example.test/*' => Http::response(['ok' => true])]);

    Http::post('https://status.example.test/ping', ['probe' => 'kept']);

    $requests = gameOpsTelescopeEntries(EntryType::CLIENT_REQUEST);

    expect($requests)->toHaveCount(1)
        ->and($requests[0]->content['payload'])->toBe(['probe' => 'kept'])
        ->and($requests[0]->content['response'])->toBe(['ok' => true]);
});

it('masks the join password MatchSessionLive carries to Competition', function (): void {
    event(new MatchSessionLive(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: '01JMATCH000000000000000000',
        brandId: (string) $this->brand->getKey(),
        deploymentId: '01JDEPLOYMENT0000000000000',
        connectHost: '10.99.142.111',
        connectPort: 27015,
        tvPort: 27020,
        serverPassword: 'join-me-secret-4711',
        startedAt: '2026-11-21T18:05:00+00:00',
    ));

    $events = array_values(array_filter(
        gameOpsTelescopeEntries(EntryType::EVENT),
        static fn (IncomingEntry $entry): bool => $entry->content['name'] === MatchSessionLive::class,
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->content['payload']['serverPassword'])->toBe('********')
        ->and($events[0]->content['payload']['connectHost'])->toBe('10.99.142.111')
        ->and(json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR))->not->toContain('join-me-secret-4711');
});

it('records no GameChatReceived, the event that carries a chat line\'s text', function (): void {
    event(new GameChatReceived(
        matchId: '01JMATCH000000000000000000',
        brandId: (string) $this->brand->getKey(),
        sessionId: '01JSESSION0000000000000000',
        userId: null,
        playerName: 'alpha1',
        message: 'chat-text-4711',
        saidAt: '2026-11-21T18:30:00.000000+00:00',
    ));

    expect(json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR))->not->toContain('chat-text-4711');
});

it('records a queued chat report without the SteamID, the name or the text', function (): void {
    (new JobWatcher([]))->register(app());
    $session = MatchSession::factory()->create(['state' => MatchSessionState::Waiting]);

    HandleHandlerWebhook::dispatch((string) $session->getKey(), (new HandlerReport(
        kind: HandlerReportKind::ChatLine,
        scores: [],
        winnerEntrantId: null,
        maps: [],
        occurredAt: CarbonImmutable::now(),
        chat: ['steam_id64' => '76561198004711', 'player_name' => 'nick-4711', 'message' => 'chat-text-4711', 'team_chat' => false],
    ))->toArray());

    $jobs = gameOpsTelescopeEntries(EntryType::JOB);
    $recorded = json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR);

    expect($jobs)->not->toBeEmpty()
        ->and($recorded)->not->toContain('76561198004711')
        ->and($recorded)->not->toContain('nick-4711')
        ->and($recorded)->not->toContain('chat-text-4711');
});

it('records the TMT2 webhook request without its body', function (): void {
    (new RequestWatcher([]))->register(app());
    $session = MatchSession::factory()->create([
        'state' => MatchSessionState::Live,
        'webhook_token_hash' => hash('sha256', 'telescope-token'),
    ]);
    Queue::fake([HandleHandlerWebhook::class]);

    $this->postJson(
        route('api.game-ops.webhooks.tmt2', ['session' => $session->getKey()], absolute: false),
        [
            'type' => 'CHAT',
            'timestamp' => '2026-11-21T18:30:00.000Z',
            'matchPassthrough' => (string) $session->getKey(),
            'player' => ['steamId64' => '76561198004711', 'name' => 'nick-4711'],
            'message' => 'chat-text-4711',
            'isTeamChat' => false,
        ],
        ['X-Konventix-Session-Token' => 'telescope-token'],
    )->assertOk();

    $requests = gameOpsTelescopeEntries(EntryType::REQUEST);
    $recorded = json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR);

    expect($requests)->toHaveCount(1)
        ->and($requests[0]->content['payload'])->toBe(UnrecordedBodies::OMITTED)
        ->and($recorded)->not->toContain('76561198004711')
        ->and($recorded)->not->toContain('nick-4711')
        ->and($recorded)->not->toContain('chat-text-4711')
        ->and($recorded)->not->toContain('telescope-token');
});

it('records no MatchRoomMessagePosted, the event that carries a match-room line\'s text', function (): void {
    event(new MatchRoomMessagePosted('01JMATCH000000000000000000', (string) $this->brand->getKey(), '01JROOM0000000000000000000', '01JMESSAGE0000000000000000', 'alpha1', false, 'room-text-4711'));

    expect(json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR))->not->toContain('room-text-4711');
});

it('records a queued relay job without the line', function (): void {
    (new JobWatcher([]))->register(app());
    $session = MatchSession::factory()->live()->create();

    RelayChatLine::dispatch((string) $session->getKey(), '01JMESSAGE0000000000000000', '[Web] alpha1: relay-text-4711');

    $jobs = gameOpsTelescopeEntries(EntryType::JOB);
    $recorded = json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR);

    expect($jobs)->not->toBeEmpty()
        ->and($recorded)->not->toContain('relay-text-4711');
});

it('queues a chat report and a relay line encrypted, so Redis, Horizon and failed_jobs hold ciphertext', function (): void {
    expect(HandleHandlerWebhook::class)->toImplement(ShouldBeEncrypted::class)
        ->and(RelayChatLine::class)->toImplement(ShouldBeEncrypted::class);
});

it('records no SteamID or chat text through the query recorder, for the account lookup or the room line', function (): void {
    (new QueryWatcher(['enabled' => true, 'slow' => 100]))->register(app());
    ['match' => $match] = chatBridgeMatch($this->brand);
    PlayerGameAccount::factory()->create(['provider' => 'steam', 'provider_user_id' => '76561198004711']);
    $session = MatchSession::factory()->live()->create([
        'brand_id' => $this->brand->getKey(),
        'competition_match_id' => $match->getKey(),
    ]);
    Telescope::flushEntries();

    HandleHandlerWebhook::dispatchSync((string) $session->getKey(), (new HandlerReport(
        kind: HandlerReportKind::ChatLine,
        scores: [],
        winnerEntrantId: null,
        maps: [],
        occurredAt: CarbonImmutable::now(),
        chat: ['steam_id64' => '76561198004711', 'player_name' => 'nick-4711', 'message' => 'chat-text-4711', 'team_chat' => false],
    ))->toArray());

    $queries = gameOpsTelescopeEntries(EntryType::QUERY);
    $recorded = json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR);

    // The line was stored (so the lookup and the insert did run), checked
    // after the snapshot because the check is a query itself.
    expect(Message::withoutBrandScope()->where('body', 'chat-text-4711')->exists())->toBeTrue();

    expect($queries)->not->toBeEmpty()
        ->and($recorded)->not->toContain('76561198004711')
        ->and($recorded)->not->toContain('nick-4711')
        ->and($recorded)->not->toContain('chat-text-4711');
});

it('records no SteamID or chat text through the Redis recorder when a chat job is queued', function (): void {
    (new RedisWatcher([]))->register(app());
    $session = MatchSession::factory()->live()->create();
    Telescope::flushEntries();

    HandleHandlerWebhook::dispatch((string) $session->getKey(), (new HandlerReport(
        kind: HandlerReportKind::ChatLine,
        scores: [],
        winnerEntrantId: null,
        maps: [],
        occurredAt: CarbonImmutable::now(),
        chat: ['steam_id64' => '76561198004711', 'player_name' => 'nick-4711', 'message' => 'chat-text-4711', 'team_chat' => false],
    ))->toArray())->onConnection('redis')->onQueue('telescope-redis-test');
    RelayChatLine::dispatch((string) $session->getKey(), '01JMESSAGE0000000000000000', '[Web] alpha1: relay-text-4711')
        ->onConnection('redis')->onQueue('telescope-redis-test');

    $commands = gameOpsTelescopeEntries(EntryType::REDIS);
    $recorded = json_encode(Telescope::$entriesQueue, JSON_THROW_ON_ERROR);
    Queue::connection('redis')->clear('telescope-redis-test');

    expect($commands)->not->toBeEmpty()
        ->and($recorded)->not->toContain('76561198004711')
        ->and($recorded)->not->toContain('nick-4711')
        ->and($recorded)->not->toContain('chat-text-4711')
        ->and($recorded)->not->toContain('relay-text-4711');
});

it('masks the bindings of a query that touches the account lookup or writes a community message', function (): void {
    $lookup = IncomingEntry::make([
        'connection' => 'pgsql',
        'sql' => 'select "user_id" from "game_ops_player_accounts" where "provider" = \'steam\' and "provider_user_id" = \'76561198004711\'',
        'bindings' => ['steam', '76561198004711'],
    ])->type(EntryType::QUERY);
    $insert = IncomingEntry::make([
        'connection' => 'pgsql',
        'sql' => 'insert into "community_messages" ("author_label", "body") values (\'nick-4711\', \'chat-text-4711\')',
        'bindings' => ['nick-4711', 'chat-text-4711'],
    ])->type(EntryType::QUERY);
    $other = IncomingEntry::make(['connection' => 'pgsql', 'sql' => 'select 1', 'bindings' => []])->type(EntryType::QUERY);

    foreach ([$lookup, $insert, $other] as $entry) {
        foreach (Telescope::$filterUsing as $filter) {
            $filter($entry);
        }
    }

    expect(json_encode([$lookup->content, $insert->content], JSON_THROW_ON_ERROR))
        ->not->toContain('76561198004711')->not->toContain('nick-4711')->not->toContain('chat-text-4711')
        ->and($other->content['sql'])->toBe('select 1');
});

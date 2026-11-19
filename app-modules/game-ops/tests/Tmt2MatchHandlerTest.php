<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Matches\MatchSide;
use Konventix\GameOps\Matches\MatchSpec;
use Konventix\GameOps\Matches\Tmt2\ElectionSteps;
use Konventix\GameOps\Matches\Tmt2\Tmt2MatchHandler;
use Konventix\GameOps\Matches\Tmt2\Tmt2Text;
use Konventix\GameOps\Matches\WebhookTarget;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;

/**
 * The TMT2 driver behind `MatchHandler` (spec §7.2, D-GOP-06). TMT2's own
 * API is faked at the HTTP edge; what is asserted is the body Konventix
 * sends (spec §6.4) and what it makes of each answer.
 *
 * The secret test pins Review Focus #4: TMT2 answering 500 with the posted
 * body echoed back — RCON password included — must not put that password
 * into the exception GameOps logs and stores as `failure_detail`.
 */
const TMT2_BASE = 'tmt2.cs2.svc.cluster.local:8080';
const TMT2_RCON = 'rcon-secret-4711';

beforeEach(function (): void {
    $this->withBrand();
});

/**
 * @return array{0: MatchSpec, 1: ServerEndpoint, 2: ServerCredentials, 3: WebhookTarget}
 */
function tmt2HandlerArguments(int $bestOf = 3): array
{
    $pool = ['de_ancient', 'de_anubis', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke', 'de_train'];

    return [
        new MatchSpec(
            sessionId: '01JSESSION0000000000000000',
            sides: [
                new MatchSide('01JENTRANTA000000000000000', 'Alpha', ['76561198000000001', '76561198000000003']),
                new MatchSide('01JENTRANTB000000000000000', 'Bravo', ['76561198000000002']),
            ],
            bestOf: $bestOf,
            mapPool: $pool,
        ),
        new ServerEndpoint('10.99.142.111', 27015, 27020),
        new ServerCredentials(TMT2_RCON, 'sxlan-4711'),
        new WebhookTarget(
            'http://konventix-web.konventix.svc.cluster.local:8000/api/game-ops/webhooks/tmt2/01JSESSION0000000000000000',
            ['X-Konventix-Session-Token' => 'session-token-xyz'],
        ),
    ];
}

it('creates the match with the spec §6.4 body and answers TMT2\'s match id', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([], 200),
        TMT2_BASE.'/api/matches' => Http::response(gameOpsTmt2Fixture('match-created'), 201),
    ]);
    $connection = gameOpsTmt2Connection();

    $id = app(Tmt2MatchHandler::class)->configure($connection, ...tmt2HandlerArguments());

    expect($id)->toBe('tmt-7f3a9c');

    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'POST') {
            return false;
        }

        expect($request->method())->toBe('POST')
            ->and($request->url())->toBe('http://'.TMT2_BASE.'/api/matches')
            ->and($request->header('Authorization'))->toBe(['Bearer tmt2-test-token'])
            ->and($request->data())->toBe([
                'passthrough' => '01JSESSION0000000000000000',
                'mapPool' => ['de_ancient', 'de_anubis', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke', 'de_train'],
                'teamA' => [
                    'name' => 'Alpha',
                    'passthrough' => '01JENTRANTA000000000000000',
                    'playerSteamIds64' => ['76561198000000001', '76561198000000003'],
                ],
                'teamB' => [
                    'name' => 'Bravo',
                    'passthrough' => '01JENTRANTB000000000000000',
                    'playerSteamIds64' => ['76561198000000002'],
                ],
                'electionSteps' => ElectionSteps::for(3, 7),
                'gameServer' => ['ip' => '10.99.142.111', 'port' => 27015, 'rconPassword' => TMT2_RCON],
                'webhookUrl' => 'http://konventix-web.konventix.svc.cluster.local:8000/api/game-ops/webhooks/tmt2/01JSESSION0000000000000000',
                'webhookHeaders' => ['X-Konventix-Session-Token' => 'session-token-xyz'],
                'mode' => 'SINGLE',
                'canClinch' => true,
                'matchEndAction' => 'NONE',
            ]);

        return true;
    });
});

it('keeps the RCON password and the token out of every error when TMT2 echoes the request back', function (): void {
    Log::spy();
    Http::fake([TMT2_BASE.'/api/matches?*' => Http::response([], 200), TMT2_BASE.'/api/matches' => fn (Request $request) => Http::response([
        'error' => 'Internal Server Error',
        'received' => $request->data(),
        'authorization' => $request->header('Authorization'),
    ], 500)]);

    try {
        app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments());
        $this->fail('A 500 must throw.');
    } catch (HandlerUnavailable $exception) {
        expect($exception->getMessage())->toContain('500')
            ->and((string) $exception)->not->toContain(TMT2_RCON)
            ->and((string) $exception)->not->toContain('tmt2-test-token')
            ->and((string) $exception)->not->toContain('sxlan-4711');
    }

    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
});

it('refuses a rejected token and a rejected body without retrying, and says neither secret', function (): void {
    Http::fake([TMT2_BASE.'/api/matches?*' => Http::response([], 200), TMT2_BASE.'/api/matches' => Http::sequence()
        ->push(['message' => 'Unauthorized'], 401)
        ->push(['message' => 'mapPool must not be empty', 'echo' => TMT2_RCON], 400)]);
    $connection = gameOpsTmt2Connection();

    expect(fn () => app(Tmt2MatchHandler::class)->configure($connection, ...tmt2HandlerArguments()))
        ->toThrow(HandlerRejected::class, 'TMT2 refused the token (401).');

    try {
        app(Tmt2MatchHandler::class)->configure($connection, ...tmt2HandlerArguments());
        $this->fail('A 400 must throw.');
    } catch (HandlerRejected $exception) {
        expect((string) $exception)->not->toContain(TMT2_RCON)
            ->and($exception->getMessage())->toContain('400');
    }
});

it('marks its requests as TMT2 calls and counts a refusal and an outage', function (): void {
    $connection = gameOpsTmt2Connection();
    Http::fake([TMT2_BASE.'/api/matches?*' => Http::response([], 200), TMT2_BASE.'/api/matches' => Http::response(['message' => 'bad'], 400)]);

    expect(fn () => app(Tmt2MatchHandler::class)->configure($connection, ...tmt2HandlerArguments()))->toThrow(HandlerRejected::class);

    Http::assertSent(fn (Request $request): bool => ($request->attributes()[GameOpsMetrics::PROVIDER_ATTRIBUTE] ?? null) === 'tmt2');
    Http::assertNotSent(fn (Request $request): bool => ($request->attributes()[GameOpsMetrics::PROVIDER_ATTRIBUTE] ?? null) !== 'tmt2');

    Http::fake(['*' => Http::failedConnection('cURL error 7')]);

    expect(fn () => app(Tmt2MatchHandler::class)->configure($connection, ...tmt2HandlerArguments()))->toThrow(HandlerUnavailable::class);

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_provider_calls_total{provider="tmt2",outcome="client_error"} 1')
        ->toContain('konventix_game_ops_provider_calls_total{provider="tmt2",outcome="unreachable"}');
});

it('reports an unreachable TMT2 as unavailable', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to tmt2.cs2.svc.cluster.local port 8080'));

    expect(fn () => app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments()))
        ->toThrow(HandlerUnavailable::class, 'TMT2 did not answer GET /api/matches.');
});

it('refuses a match with more than two sides before calling TMT2', function (): void {
    Http::fake();
    [$spec, $server, $credentials, $webhook] = tmt2HandlerArguments();
    $three = new MatchSpec($spec->sessionId, [...$spec->sides, new MatchSide('01JENTRANTC000000000000000', 'Charlie', [])], 1, $spec->mapPool);

    expect(fn () => app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), $three, $server, $credentials, $webhook))
        ->toThrow(HandlerRejected::class);
    Http::assertNothingSent();
});

it('reads the match state, and a 404 as a match TMT2 no longer knows', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(gameOpsTmt2Fixture('match-state'), 200),
        TMT2_BASE.'/api/matches/tmt-gone' => Http::response(['message' => 'not found'], 404),
    ]);
    $connection = gameOpsTmt2Connection();

    $live = app(Tmt2MatchHandler::class)->state($connection, 'tmt-7f3a9c');
    $gone = app(Tmt2MatchHandler::class)->state($connection, 'tmt-gone');

    expect($live->known)->toBeTrue()
        ->and($live->state)->toBe('MATCH_MAP')
        ->and($live->finished)->toBeFalse()
        ->and($live->isSignOfLife())->toBeTrue()
        ->and($gone->known)->toBeFalse()
        ->and($gone->state)->toBeNull()
        ->and($gone->isSignOfLife())->toBeFalse();
});

it('reads a finished or stopped match as known but no sign of life', function (array $overrides, bool $finished): void {
    Http::fake([
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response([...gameOpsTmt2Fixture('match-state'), ...$overrides], 200),
    ]);

    $state = app(Tmt2MatchHandler::class)->state(gameOpsTmt2Connection(), 'tmt-7f3a9c');

    expect($state->known)->toBeTrue()
        ->and($state->finished)->toBe($finished)
        ->and($state->isSignOfLife())->toBe(! $finished);
})->with([
    'finished' => [['state' => 'FINISHED', 'isStopped' => false], true],
    'stopped mid-map' => [['state' => 'MATCH_MAP', 'isStopped' => true], true],
    'running' => [['state' => 'MATCH_MAP', 'isStopped' => false], false],
]);

it('reads a finished match\'s result the way TMT2 builds MATCH_END, keyed by the team passthroughs (D-GOP-34)', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(gameOpsTmt2Fixture('match-finished', ['__ENTRANT_A__' => '01JENTRANTA000000000000000', '__ENTRANT_B__' => '01JENTRANTB000000000000000', '__NAME_A__' => 'Alpha', '__NAME_B__' => 'Bravo', '__SESSION__' => '01JSESSION0000000000000000']), 200),
    ]);

    $report = app(Tmt2MatchHandler::class)->result(gameOpsTmt2Connection(), 'tmt-7f3a9c');

    expect($report?->kind)->toBe(HandlerReportKind::MatchEnd)
        ->and($report?->scores)->toBe(['01JENTRANTA000000000000000' => 2, '01JENTRANTB000000000000000' => 1])
        ->and($report?->winnerEntrantId)->toBe('01JENTRANTA000000000000000')
        ->and($report?->maps)->toBe([
            ['name' => 'de_mirage', 'scores' => ['01JENTRANTA000000000000000' => 13, '01JENTRANTB000000000000000' => 9]],
            ['name' => 'de_nuke', 'scores' => ['01JENTRANTA000000000000000' => 7, '01JENTRANTB000000000000000' => 13]],
            ['name' => 'de_inferno', 'scores' => ['01JENTRANTA000000000000000' => 13, '01JENTRANTB000000000000000' => 11]],
        ]);
});

it('counts a team\'s advantage and only finished maps, and names no winner on a draw', function (): void {
    $match = gameOpsTmt2Fixture('match-finished', ['__ENTRANT_A__' => 'A', '__ENTRANT_B__' => 'B']);
    $match['teamB']['advantage'] = 1;
    $match['matchMaps'][2]['state'] = 'PENDING';
    $draw = $match;
    $draw['teamB']['advantage'] = 0;
    Http::fake([TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::sequence()->push($match)->push($draw)]);
    $connection = gameOpsTmt2Connection();

    $report = app(Tmt2MatchHandler::class)->result($connection, 'tmt-7f3a9c');

    expect($report?->scores)->toBe(['A' => 1, 'B' => 2])
        ->and($report?->winnerEntrantId)->toBe('B')
        ->and($report?->maps)->toHaveCount(2)
        ->and(app(Tmt2MatchHandler::class)->result($connection, 'tmt-7f3a9c')?->winnerEntrantId)->toBeNull();
});

it('reads no result for a match that is running, stopped, unknown or cannot be oriented', function (int $status, array $overrides): void {
    $match = [...gameOpsTmt2Fixture('match-finished', ['__ENTRANT_A__' => 'A', '__ENTRANT_B__' => 'B']), ...$overrides];
    Http::fake([TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response($status === 404 ? ['message' => 'not found'] : $match, $status)]);

    expect(app(Tmt2MatchHandler::class)->result(gameOpsTmt2Connection(), 'tmt-7f3a9c'))->toBeNull();
})->with([
    'running' => [200, ['state' => 'MATCH_MAP', 'isStopped' => false]],
    'stopped mid-map' => [200, ['state' => 'MATCH_MAP', 'isStopped' => true]],
    'unknown' => [404, []],
    'one passthrough missing' => [200, ['teamB' => ['name' => 'Bravo', 'advantage' => 0]]],
    'the same passthrough twice' => [200, ['teamB' => ['name' => 'Bravo', 'passthrough' => 'A', 'advantage' => 0]]],
]);

it('aborts with a DELETE, treats an unknown match as aborted, and surfaces a 5xx', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(null, 204),
        TMT2_BASE.'/api/matches/tmt-gone' => Http::response(['message' => 'not found'], 404),
        TMT2_BASE.'/api/matches/tmt-broken' => Http::response(['message' => 'boom'], 503),
    ]);
    $connection = gameOpsTmt2Connection();

    app(Tmt2MatchHandler::class)->abort($connection, 'tmt-7f3a9c');
    app(Tmt2MatchHandler::class)->abort($connection, 'tmt-gone');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === 'http://'.TMT2_BASE.'/api/matches/tmt-7f3a9c');

    expect(fn () => app(Tmt2MatchHandler::class)->abort($connection, 'tmt-broken'))
        ->toThrow(HandlerUnavailable::class);
});

it('maps MATCH_END onto the entrants by slot and takes the winner from the winner\'s passthrough', function (): void {
    $sides = ['01JENTRANTA000000000000000', '01JENTRANTB000000000000000'];
    $payload = gameOpsTmt2Fixture('match-end', [
        '__SESSION__' => '01JSESSION0000000000000000',
        '__ENTRANT_A__' => $sides[0],
        '__ENTRANT_B__' => $sides[1],
        '__NAME_A__' => 'Alpha',
        '__NAME_B__' => 'Bravo',
    ]);

    $report = app(Tmt2MatchHandler::class)->parseWebhook($payload, $sides);

    expect($report?->kind)->toBe(HandlerReportKind::MatchEnd)
        ->and($report->scores)->toBe([$sides[0] => 2, $sides[1] => 1])
        ->and($report->winnerEntrantId)->toBe($sides[0])
        ->and($report->maps)->toBe([
            ['name' => 'de_mirage', 'scores' => [$sides[0] => 13, $sides[1] => 9]],
            ['name' => 'de_nuke', 'scores' => [$sides[0] => 7, $sides[1] => 13]],
            ['name' => 'de_inferno', 'scores' => [$sides[0] => 13, $sides[1] => 11]],
        ])
        ->and($report->occurredAt->toIso8601String())->toBe('2026-11-21T19:42:10+00:00');
});

it('names no winner for a draw and ignores a winner passthrough that is not a side', function (): void {
    $sides = ['01JENTRANTA000000000000000', '01JENTRANTB000000000000000'];
    $draw = gameOpsTmt2Fixture('match-end', ['__ENTRANT_A__' => $sides[0], '__ENTRANT_B__' => $sides[1]]);
    $draw['wonMapsTeamA'] = 1;
    $draw['wonMapsTeamB'] = 1;
    $draw['winnerTeam'] = null;

    $stranger = gameOpsTmt2Fixture('match-end', ['__ENTRANT_A__' => '01JSOMEBODYELSE00000000000', '__ENTRANT_B__' => $sides[1]]);

    expect(app(Tmt2MatchHandler::class)->parseWebhook($draw, $sides)?->winnerEntrantId)->toBeNull()
        // 2:1 for team A by the maps, whatever the winner object claims.
        ->and(app(Tmt2MatchHandler::class)->parseWebhook($stranger, $sides)?->winnerEntrantId)->toBe($sides[0]);
});

it('reads MAP_END as a map result, ROUND_END as progress, CHAT as a chat line, and ignores unknown types', function (): void {
    $sides = ['01JENTRANTA000000000000000', '01JENTRANTB000000000000000'];
    $replace = ['__ENTRANT_A__' => $sides[0], '__ENTRANT_B__' => $sides[1]];
    $handler = app(Tmt2MatchHandler::class);

    $mapEnd = $handler->parseWebhook(gameOpsTmt2Fixture('map-end', $replace), $sides);
    $roundEnd = $handler->parseWebhook(gameOpsTmt2Fixture('round-end', $replace), $sides);

    expect($mapEnd?->kind)->toBe(HandlerReportKind::MapEnd)
        ->and($mapEnd->maps)->toBe([['name' => 'de_mirage', 'scores' => [$sides[0] => 13, $sides[1] => 9]]])
        ->and($mapEnd->winnerEntrantId)->toBe($sides[0])
        ->and($roundEnd?->kind)->toBe(HandlerReportKind::Progress)
        ->and($roundEnd->scores)->toBe([])
        ->and($handler->parseWebhook(gameOpsTmt2Fixture('chat', $replace), $sides)?->kind)->toBe(HandlerReportKind::ChatLine)
        ->and($handler->parseWebhook(['type' => 'SOMETHING_NEW'], $sides))->toBeNull()
        ->and($handler->parseWebhook(gameOpsTmt2Fixture('match-end', $replace), [$sides[0]]))->toBeNull();
});

it('reads MATCH_STOP as the match stopped in TMT2 (guide §4.6)', function (): void {
    $sides = ['01JENTRANTA000000000000000', '01JENTRANTB000000000000000'];

    $report = app(Tmt2MatchHandler::class)->parseWebhook(gameOpsTmt2Fixture('match-stop', ['__SESSION__' => '01JSESSION0000000000000000']), $sides);

    expect($report?->kind)->toBe(HandlerReportKind::Stopped)
        ->and($report->scores)->toBe([])
        ->and($report->winnerEntrantId)->toBeNull()
        ->and($report->maps)->toBe([])
        ->and($report->occurredAt->toIso8601String())->toBe('2026-11-21T18:47:12+00:00');
});

it('talks to TMT2 on the internal ingress the same way', function (): void {
    Http::fake([
        'tmt.example.org/api/matches?*' => Http::response([], 200),
        'tmt.example.org/api/matches' => Http::response(gameOpsTmt2Fixture('match-created'), 201),
    ]);

    $id = app(Tmt2MatchHandler::class)->configure(
        gameOpsTmt2Connection(['base_url' => 'https://tmt.example.org']),
        ...tmt2HandlerArguments(1),
    );

    expect($id)->toBe('tmt-7f3a9c');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://tmt.example.org/api/matches'
        && $request['matchEndAction'] === 'NONE'
        && ! array_key_exists('tmtLogAddress', $request->data())
        && $request['gameServer'] === ['ip' => '10.99.142.111', 'port' => 27015, 'rconPassword' => TMT2_RCON]);
});

it('resolves TMT2 for CS2', function (): void {
    expect(app(MatchHandlerResolver::class)->for(GameEngine::Cs2))->toBeInstanceOf(Tmt2MatchHandler::class);
});

/**
 * What TMT2 lists for a session's passthrough: `IMatchResponse` rows with the
 * fields GameOps reads.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tmt2ListedMatch(array $overrides = []): array
{
    return [
        'id' => 'tmt-7f3a9c',
        'passthrough' => '01JSESSION0000000000000000',
        'state' => 'MATCH_MAP',
        'isStopped' => false,
        'createdAt' => 1795283400000,
        'gameServer' => ['ip' => '10.99.142.111', 'port' => 27015, 'rconPassword' => TMT2_RCON],
        // What `tmt2HandlerArguments()` would create, plus a field of TMT2's own.
        'mapPool' => ['de_ancient', 'de_anubis', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke', 'de_train'],
        'teamA' => ['name' => 'Alpha', 'passthrough' => '01JENTRANTA000000000000000', 'playerSteamIds64' => ['76561198000000003', '76561198000000001'], 'advantage' => 0],
        'teamB' => ['name' => 'Bravo', 'passthrough' => '01JENTRANTB000000000000000', 'playerSteamIds64' => ['76561198000000002'], 'advantage' => 0],
        'electionSteps' => ElectionSteps::for(3, 7),
        ...$overrides,
    ];
}

it('reuses the match an unanswered earlier configure left behind, hands it the new webhook token and creates no second one', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([tmt2ListedMatch()], 200),
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(null, 204),
    ]);

    $id = app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments());

    expect($id)->toBe('tmt-7f3a9c');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'http://'.TMT2_BASE.'/api/matches?passthrough=01JSESSION0000000000000000');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && $request->url() === 'http://'.TMT2_BASE.'/api/matches/tmt-7f3a9c'
        && $request->data() === [
            'webhookUrl' => 'http://konventix-web.konventix.svc.cluster.local:8000/api/game-ops/webhooks/tmt2/01JSESSION0000000000000000',
            'webhookHeaders' => ['X-Konventix-Session-Token' => 'session-token-xyz'],
        ]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' || $request->method() === 'DELETE');
});

it('stops duplicates and a match still on an earlier attempt\'s server, and creates a match when none is usable', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([
            tmt2ListedMatch(['id' => 'tmt-stale', 'createdAt' => 1, 'gameServer' => ['ip' => '10.99.1.1', 'port' => 27015, 'rconPassword' => 'x']]),
            tmt2ListedMatch(['id' => 'tmt-stopped', 'isStopped' => true]),
            tmt2ListedMatch(['id' => 'tmt-finished', 'state' => 'FINISHED']),
            tmt2ListedMatch(['id' => 'tmt-other', 'passthrough' => '01JOTHERSESSION0000000000']),
        ], 200),
        TMT2_BASE.'/api/matches/tmt-stale' => Http::response(null, 204),
        TMT2_BASE.'/api/matches' => Http::response(gameOpsTmt2Fixture('match-created'), 201),
    ]);

    $id = app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments());

    expect($id)->toBe('tmt-7f3a9c');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/matches/tmt-stale'));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE' && ! str_ends_with($request->url(), '/api/matches/tmt-stale'));
});

it('keeps the oldest match on this server and stops the other duplicate', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([
            tmt2ListedMatch(['id' => 'tmt-second', 'createdAt' => 2]),
            tmt2ListedMatch(['id' => 'tmt-first', 'createdAt' => 1]),
        ], 200),
        TMT2_BASE.'/api/matches/*' => Http::response(null, 204),
    ]);

    expect(app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments()))->toBe('tmt-first');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/matches/tmt-second'));
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('does not follow a redirect with the body and the RCON password', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([], 200),
        TMT2_BASE.'/api/matches' => Http::response('', 307, ['Location' => 'http://evil.example/api/matches']),
        'evil.example/*' => Http::response(gameOpsTmt2Fixture('match-created'), 201),
    ]);

    expect(fn () => app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments()))
        ->toThrow(HandlerRejected::class, '307');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.example'));
});

it('leaves a MATCH_END out when the named winner contradicts the scores', function (): void {
    $sides = ['01JENTRANTA000000000000000', '01JENTRANTB000000000000000'];
    $payload = gameOpsTmt2Fixture('match-end', ['__ENTRANT_A__' => $sides[0], '__ENTRANT_B__' => $sides[1]]);
    // 2:1 for team A by the maps, but the winner object names team B.
    $payload['winnerTeam']['passthrough'] = $sides[1];

    expect(app(Tmt2MatchHandler::class)->parseWebhook($payload, $sides))->toBeNull();

    // Equal scores with a named winner (an advantage decided it) stay as the winner says.
    $payload['wonMapsTeamA'] = 1;
    $payload['wonMapsTeamB'] = 1;

    expect(app(Tmt2MatchHandler::class)->parseWebhook($payload, $sides)?->winnerEntrantId)->toBe($sides[1]);
});

/**
 * TMT2 turns a team name into `mp_teamname_N "<name>"` rcon commands, so a
 * name a participant picked must never carry a quote, `;` or a line break to
 * the game server (0.21.0 final review, rcon injection). Filtered on our
 * side; TMT2's own escaping is not relied on.
 */
it('sends only filtered team names and steam ids to TMT2', function (string $given, string $expected): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([], 200),
        TMT2_BASE.'/api/matches' => Http::response(gameOpsTmt2Fixture('match-created'), 201),
    ]);
    [$spec, $server, $credentials, $webhook] = tmt2HandlerArguments();
    $spec = new MatchSpec(
        $spec->sessionId,
        [
            new MatchSide('01JENTRANTA000000000000000', $given, ['76561198000000001', "7656;quit\n"]),
            new MatchSide('01JENTRANTB000000000000000', $given, []),
        ],
        $spec->bestOf,
        $spec->mapPool,
    );

    app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), $spec, $server, $credentials, $webhook);

    Http::assertSent(function (Request $request) use ($expected): bool {
        if ($request->method() !== 'POST') {
            return false;
        }

        expect($request->data()['teamA']['name'])->toBe($expected)
            ->and($request->data()['teamB']['name'])->toBe($expected === 'Team 1' ? 'Team 2' : $expected)
            ->and($request->data()['teamA']['playerSteamIds64'])->toBe(['76561198000000001']);

        return true;
    });
})->with([
    'a normal name stays' => ['Team Alpha-1_x.y', 'Team Alpha-1_x.y'],
    'a name with umlauts stays' => ['Füchse Ärger', 'Füchse Ärger'],
    'quote and semicolon' => ['x"; rcon_password hack; "', 'x rcon_password hack'],
    'single quote and backslash' => ["O'Neil\\x", 'ONeilx'],
    'line breaks and tabs' => ["a\r\nquit\n\tb", 'aquitb'],
    'fullwidth lookalikes' => ['ａ＂；quit', 'aquit'],
    'control characters' => ["a\x00b\x1bc", 'abc'],
    'nothing left falls back' => ['";\'\\', 'Team 1'],
    'an empty name falls back' => ['', 'Team 1'],
]);

it('cuts a team name to 32 characters and keeps the filter a fixed point', function (): void {
    expect(Tmt2Text::teamName(str_repeat('a', 80), 'Team 1'))->toBe(str_repeat('a', 32))
        ->and(Tmt2Text::teamName(str_repeat('ᄀ', 80), 'Team 1'))->not->toBe('Team 1')
        ->and(mb_strlen(Tmt2Text::teamName(str_repeat('ᄀ', 80), 'Team 1')))->toBeLessThanOrEqual(32)
        ->and(Tmt2Text::teamName(Tmt2Text::teamName('a"b;c', 'Team 1'), 'Team 1'))->toBe('abc');
});

it('keeps only map names TMT2 can read as a map', function (): void {
    expect(Tmt2Text::mapName('de_dust2'))->toBe('de_dust2')
        ->and(Tmt2Text::mapName('workshop/123456/de_cool-map.v2'))->toBe('workshop/123456/de_cool-map.v2')
        ->and(Tmt2Text::mapName("de_x\"; quit\n"))->toBe('de_xquit');
});

it('reconfigures a reused match whose roster or map pool changed since the first attempt (#424)', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([tmt2ListedMatch([
            'state' => 'ELECTION',
            'teamB' => ['name' => 'Bravo', 'passthrough' => '01JENTRANTB000000000000000', 'playerSteamIds64' => ['76561198000000099']],
            'mapPool' => ['de_ancient', 'de_anubis', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke', 'de_vertigo'],
        ])], 200),
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(null, 204),
    ]);

    app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments());

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && array_keys($request->data()) === ['mapPool', 'teamB', 'webhookUrl', 'webhookHeaders']
        && $request->data()['teamB']['playerSteamIds64'] === ['76561198000000002']
        && $request->data()['mapPool'][6] === 'de_train');
});

it('sends a reused match every field its listing does not show (#424)', function (): void {
    $listed = tmt2ListedMatch(['state' => 'ELECTION']);
    unset($listed['teamA'], $listed['electionSteps']);

    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([$listed], 200),
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(null, 204),
    ]);

    app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments());

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && array_keys($request->data()) === ['teamA', 'electionSteps', 'webhookUrl', 'webhookHeaders']);
});

it('never reconfigures a reused match that is already running, it only hands it the new webhook (review S3a M1)', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([tmt2ListedMatch([
            'state' => 'MATCH_MAP',
            'mapPool' => ['de_ancient', 'de_vertigo'],
        ])], 200),
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(null, 204),
    ]);

    app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments());

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && array_keys($request->data()) === ['webhookUrl', 'webhookHeaders']);
});

it('does not reconfigure a not-yet-started match whose pool and steps TMT2 lists in its own order and shape (review S3a M2)', function (): void {
    $steps = array_map(
        static fn (array $step): array => [...$step, 'id' => 'tmt-extra'],
        ElectionSteps::for(3, 7),
    );

    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([tmt2ListedMatch([
            'state' => 'ELECTION',
            'mapPool' => ['de_train', 'de_nuke', 'de_mirage', 'de_inferno', 'de_dust2', 'de_anubis', 'de_ancient'],
            'electionSteps' => $steps,
        ])], 200),
        TMT2_BASE.'/api/matches/tmt-7f3a9c' => Http::response(null, 204),
    ]);

    app(Tmt2MatchHandler::class)->configure(gameOpsTmt2Connection(), ...tmt2HandlerArguments());

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && array_keys($request->data()) === ['webhookUrl', 'webhookHeaders']);
});

it('treats a null we would send as covered by a null TMT2 lists, so it is not sent again (review S3c L3)', function (): void {
    $covers = new ReflectionMethod(Tmt2MatchHandler::class, 'covers');

    expect($covers->invoke(null, ['a' => null, 'b' => 1], ['a' => null, 'b' => '1', 'c' => 2]))->toBeTrue()
        ->and($covers->invoke(null, ['a' => null], ['a' => 0]))->toBeFalse()
        ->and($covers->invoke(null, ['a' => null], []))->toBeFalse();
});

it('sends the mode\'s server commands as TMT2 rconCommands for init and every map start, and nothing without any (#806)', function (): void {
    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([], 200),
        TMT2_BASE.'/api/matches' => Http::response(gameOpsTmt2Fixture('match-created'), 201),
    ]);
    $connection = gameOpsTmt2Connection();
    [$spec, $server, $credentials, $webhook] = tmt2HandlerArguments();
    $wingman = ['game_type 0', 'game_mode 2', 'mp_maxrounds 16', 'mp_overtime_enable 1', 'mp_overtime_maxrounds 6', 'mp_overtime_startmoney 10000'];

    app(Tmt2MatchHandler::class)->configure(
        $connection,
        new MatchSpec($spec->sessionId, $spec->sides, $spec->bestOf, $spec->mapPool, $wingman),
        $server,
        $credentials,
        $webhook,
    );

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->data()['rconCommands'] === ['init' => $wingman, 'match' => $wingman]);

    Http::fake([
        TMT2_BASE.'/api/matches?*' => Http::response([], 200),
        TMT2_BASE.'/api/matches' => Http::response(gameOpsTmt2Fixture('match-created'), 201),
    ]);
    app(Tmt2MatchHandler::class)->configure($connection, $spec, $server, $credentials, $webhook);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && ! array_key_exists('rconCommands', $request->data()));
});

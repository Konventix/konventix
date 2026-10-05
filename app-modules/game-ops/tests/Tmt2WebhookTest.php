<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Http\GameOpsWebhookThrottle;
use Konventix\GameOps\Jobs\HandleHandlerWebhook;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;

/**
 * TMT2's webhooks (spec §8.2, D-GOP-14). TMT2 cannot sign, so each session
 * gets a random token TMT2 sends back in `X-Konventix-Session-Token`; only
 * its SHA-256 is stored. The session ULID in the URL authenticates nothing
 * — that was LanCore's defect (inventory, competition-gameops.md).
 *
 * Order of refusals: unknown session 404, wrong token 401, finished session
 * 410, wrong passthrough 422. The controller answers fast and queues the
 * parsed report only — never the raw body.
 */
const TMT2_WEBHOOK_TOKEN = 'per-session-token-0123456789abcdef';

beforeEach(function (): void {
    $this->withBrand();
    Queue::fake([HandleHandlerWebhook::class]);
});

/**
 * @return array{0: MatchSession, 1: array<string, string>}
 */
function tmt2WebhookSession(MatchSessionState $state = MatchSessionState::Live): array
{
    $game = Game::factory()->create(['engine' => GameEngine::Cs2]);
    $mode = GameMode::factory()->create(['game_id' => $game->getKey()]);

    $entrantA = '01JENTRANTA000000000000000';
    $entrantB = '01JENTRANTB000000000000000';

    $session = MatchSession::factory()->create([
        'game_id' => $game->getKey(),
        'game_mode_id' => $mode->getKey(),
        'state' => $state,
        'handler_match_id' => 'tmt-7f3a9c',
        'webhook_token_hash' => hash('sha256', TMT2_WEBHOOK_TOKEN),
        'sides' => [
            ['entrant_id' => $entrantA, 'name' => 'Alpha', 'member_user_ids' => []],
            ['entrant_id' => $entrantB, 'name' => 'Bravo', 'member_user_ids' => []],
        ],
    ]);

    return [$session, [
        '__SESSION__' => (string) $session->getKey(),
        '__ENTRANT_A__' => $entrantA,
        '__ENTRANT_B__' => $entrantB,
        '__NAME_A__' => 'Alpha',
        '__NAME_B__' => 'Bravo',
    ]];
}

function tmt2WebhookPost(object $test, MatchSession $session, array $payload, ?string $token = TMT2_WEBHOOK_TOKEN): TestResponse
{
    return $test->postJson(
        route('api.game-ops.webhooks.tmt2', ['session' => $session->getKey()], absolute: false),
        $payload,
        $token === null ? [] : ['X-Konventix-Session-Token' => $token],
    );
}

it('lives at the path ConfigureMatch hands TMT2', function (): void {
    [$session] = tmt2WebhookSession();

    expect(route('api.game-ops.webhooks.tmt2', ['session' => $session->getKey()], absolute: false))
        ->toBe('/api/game-ops/webhooks/tmt2/'.$session->getKey());
});

it('queues a MATCH_END as a parsed report keyed by entrant', function (): void {
    [$session, $replace] = tmt2WebhookSession();

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('match-end', $replace))->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, function (HandleHandlerWebhook $job) use ($session, $replace): bool {
        $report = HandlerReport::ofArray($job->report);

        return $job->sessionId === $session->getKey()
            && $report->kind === HandlerReportKind::MatchEnd
            && $report->scores === [$replace['__ENTRANT_A__'] => 2, $replace['__ENTRANT_B__'] => 1]
            && $report->winnerEntrantId === $replace['__ENTRANT_A__'];
    });
});

it('queues a MAP_END and the MATCH_END right behind it, losing neither', function (): void {
    [$session, $replace] = tmt2WebhookSession();

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('map-end', $replace))->assertOk();
    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('match-end', $replace))->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, 2);
});

it('counts chat as a sign of life: a progress report, nothing else from the body', function (): void {
    [$session, $replace] = tmt2WebhookSession();

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('chat', $replace))->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, function (HandleHandlerWebhook $job): bool {
        $report = HandlerReport::ofArray($job->report);

        return $report->kind === HandlerReportKind::Progress
            && $report->scores === []
            && ! str_contains(json_encode($job->report), 'glhf')
            && abs($report->occurredAt->diffInSeconds(now(), false)) < 2;
    });
});

it('queues a MATCH_STOP as a stopped report, which releases the server (guide §4.6)', function (): void {
    [$session, $replace] = tmt2WebhookSession();

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('match-stop', $replace))->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, fn (HandleHandlerWebhook $job): bool => HandlerReport::ofArray($job->report)->kind === HandlerReportKind::Stopped);
});

it('never puts the raw TMT2 body into the job, even when TMT2 echoes the server', function (): void {
    [$session, $replace] = tmt2WebhookSession();
    $update = [
        'timestamp' => '2026-11-21T18:20:00.000Z',
        'matchId' => 'tmt-7f3a9c',
        'matchPassthrough' => $replace['__SESSION__'],
        'type' => 'MATCH_UPDATE',
        'path' => [],
        'value' => ['gameServer' => ['ip' => '10.99.142.111', 'port' => 27015, 'rconPassword' => 'rcon-secret-4711']],
    ];

    tmt2WebhookPost($this, $session, $update)->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, fn (HandleHandlerWebhook $job): bool => ! str_contains(serialize($job), 'rcon-secret-4711')
        && array_keys($job->report) === array_keys(HandlerReport::ofArray($job->report)->toArray()));
});

it('refuses a missing or wrong token with 401 and never logs the token', function (): void {
    Log::spy();
    [$session, $replace] = tmt2WebhookSession();
    $payload = gameOpsTmt2Fixture('match-end', $replace);

    tmt2WebhookPost($this, $session, $payload, null)->assertUnauthorized();
    tmt2WebhookPost($this, $session, $payload, 'guessed-token')->assertUnauthorized();

    Queue::assertNothingPushed();
    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context = []): bool => ! str_contains(json_encode([$message, $context]), 'guessed-token')
            && ! str_contains(json_encode([$message, $context]), TMT2_WEBHOOK_TOKEN),
    );
});

it('answers 404 for an unknown session and for one that never got a token', function (): void {
    [$session, $replace] = tmt2WebhookSession();
    $payload = gameOpsTmt2Fixture('match-end', $replace);

    $this->postJson('/api/game-ops/webhooks/tmt2/01JNOSUCHSESSION0000000000', $payload, ['X-Konventix-Session-Token' => TMT2_WEBHOOK_TOKEN])
        ->assertNotFound();

    $session->forceFill(['webhook_token_hash' => null])->save();
    tmt2WebhookPost($this, $session, $payload)->assertNotFound();
});

it('answers 410 once the session is over, so a replayed token changes nothing', function (MatchSessionState $state): void {
    [$session, $replace] = tmt2WebhookSession($state);

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('match-end', $replace))->assertStatus(410);

    Queue::assertNothingPushed();
})->with([MatchSessionState::Ended, MatchSessionState::Cancelled]);

it('refuses a body whose passthrough names another session', function (): void {
    [$session, $replace] = tmt2WebhookSession();

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('match-end', [...$replace, '__SESSION__' => '01JSOMEOTHERSESSION0000000']))
        ->assertStatus(422);

    Queue::assertNothingPushed();
});

it('takes a webhook on any host, with no brand and no session cookie', function (): void {
    [$session, $replace] = tmt2WebhookSession();
    $this->app->forgetScopedInstances();

    $this->withServerVariables(['HTTP_HOST' => 'konventix-web.konventix.svc.cluster.local:8000'])
        ->postJson('/api/game-ops/webhooks/tmt2/'.$session->getKey(), gameOpsTmt2Fixture('round-end', $replace), ['X-Konventix-Session-Token' => TMT2_WEBHOOK_TOKEN])
        ->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, 1);
});

it('refuses a bad token before it says anything about the session or the body', function (
    MatchSessionState $state,
    ?string $token,
    bool $wrongPassthrough,
): void {
    [$session, $replace] = tmt2WebhookSession($state);
    $replace['__SESSION__'] = $wrongPassthrough ? '01JSOMEOTHERSESSION0000000' : $replace['__SESSION__'];

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('match-end', $replace), $token)->assertUnauthorized();

    Queue::assertNothingPushed();
})->with([
    'ended session, wrong token' => [MatchSessionState::Ended, 'guessed-token', false],
    'ended session, no header' => [MatchSessionState::Ended, null, false],
    'live session, wrong token and wrong passthrough' => [MatchSessionState::Live, 'guessed-token', true],
    'live session, empty header' => [MatchSessionState::Live, '', false],
]);

it('answers 410 for a finished session before it looks at the passthrough', function (): void {
    [$session, $replace] = tmt2WebhookSession(MatchSessionState::Ended);

    tmt2WebhookPost($this, $session, gameOpsTmt2Fixture('match-end', [...$replace, '__SESSION__' => '01JSOMEOTHERSESSION0000000']))
        ->assertStatus(410);

    Queue::assertNothingPushed();
});

it('refuses a body that is not a JSON object with 422', function (string $raw): void {
    [$session] = tmt2WebhookSession();

    $this->call(
        'POST',
        route('api.game-ops.webhooks.tmt2', ['session' => $session->getKey()], absolute: false),
        server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_KONVENTIX_SESSION_TOKEN' => TMT2_WEBHOOK_TOKEN],
        content: $raw,
    )->assertStatus(422);

    Queue::assertNothingPushed();
})->with([
    'invalid JSON' => ['{"type": "MATCH_END", '],
    'a scalar' => ['"x"'],
]);

it('throttles TMT2 per session and address, so one match\'s burst never holds back another\'s result', function (): void {
    [$busy, $replace] = tmt2WebhookSession();
    [$quiet] = tmt2WebhookSession();
    $quiet->forceFill(['handler_match_id' => 'tmt-quiet'])->save();
    $chat = gameOpsTmt2Fixture('chat', $replace);

    for ($request = 1; $request <= GameOpsWebhookThrottle::PER_MINUTE; $request++) {
        tmt2WebhookPost($this, $busy, $chat)->assertOk();
    }

    tmt2WebhookPost($this, $busy, $chat)->assertTooManyRequests();

    $replace['__SESSION__'] = (string) $quiet->getKey();
    tmt2WebhookPost($this, $quiet, gameOpsTmt2Fixture('match-end', $replace))->assertOk();
});

it('keys the TMT2 limits by session and address, with an address-wide ceiling and one key for a non-ULID path', function (): void {
    [$session] = tmt2WebhookSession();
    $limits = fn (string $segment): array => app(GameOpsWebhookThrottle::class)->limit(
        tap(Request::create('/api/game-ops/webhooks/tmt2/'.$segment, 'POST', server: ['REMOTE_ADDR' => '10.42.0.9']), function (Request $request): void {
            $route = app('router')->getRoutes()->match($request);
            $request->setRouteResolver(fn () => $route);
        }),
    );

    $forSession = $limits((string) $session->getKey());
    $forJunk = $limits('not-a-session');

    expect($forSession)->toHaveCount(2)
        ->and($forSession[0]->key)->toBe('tmt2|'.strtolower((string) $session->getKey()).'|10.42.0.9')
        ->and($forSession[0]->maxAttempts)->toBe(300)
        ->and($forSession[1]->key)->toBe('tmt2|10.42.0.9')
        ->and($forSession[1]->maxAttempts)->toBe(GameOpsWebhookThrottle::TMT2_ADDRESS_PER_MINUTE)
        ->and($forJunk[0]->key)->toBe('tmt2|invalid|10.42.0.9');
});

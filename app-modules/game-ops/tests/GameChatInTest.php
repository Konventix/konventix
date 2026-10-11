<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\GameOps\Chat\ChatLineFilter;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\GameOps\Jobs\HandleHandlerWebhook;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\Tmt2\Tmt2MatchHandler;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;

/**
 * Game → web (spec A4.1, D-CHT-06). TMT2's `CHAT` becomes a chat report;
 * team chat, console lines (TMT2's own `say`, the relay loop guard),
 * commands and empty lines are dropped and counted before anything is
 * queued; a kept line of a running session leaves GameOps as
 * `GameChatReceived` with the linked account, never the SteamID.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
});

function gameChatInSession(MatchSessionState $state = MatchSessionState::Live): MatchSession
{
    $game = Game::factory()->create(['engine' => GameEngine::Cs2]);
    $mode = GameMode::factory()->create(['game_id' => $game->getKey()]);

    return MatchSession::factory()->create([
        'game_id' => $game->getKey(),
        'game_mode_id' => $mode->getKey(),
        'state' => $state,
        'handler_match_id' => 'tmt-7f3a9c',
        'webhook_token_hash' => hash('sha256', 'game-chat-token'),
        'sides' => [
            ['entrant_id' => '01JENTRANTA000000000000000', 'name' => 'Alpha', 'member_user_ids' => []],
            ['entrant_id' => '01JENTRANTB000000000000000', 'name' => 'Bravo', 'member_user_ids' => []],
        ],
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function gameChatInPost(MatchSession $session, array $overrides = []): TestResponse
{
    $payload = array_replace(gameOpsTmt2Fixture('chat', ['__SESSION__' => (string) $session->getKey()]), $overrides);

    return test()->postJson(
        route('api.game-ops.webhooks.tmt2', ['session' => $session->getKey()], absolute: false),
        $payload,
        ['X-Konventix-Session-Token' => 'game-chat-token'],
    );
}

/**
 * @param  array<string, mixed>  $chat
 */
function gameChatInReport(array $chat = []): HandlerReport
{
    return new HandlerReport(
        kind: HandlerReportKind::ChatLine,
        scores: [],
        winnerEntrantId: null,
        maps: [],
        occurredAt: CarbonImmutable::parse('2026-11-21T18:30:00.000Z'),
        chat: [...['steam_id64' => '76561198000000001', 'player_name' => 'alpha1', 'message' => 'glhf', 'team_chat' => false], ...$chat],
    );
}

it('reads CHAT as a chat line with the player, the text and the team flag', function (): void {
    $sides = ['01JENTRANTA000000000000000', '01JENTRANTB000000000000000'];
    $handler = app(Tmt2MatchHandler::class);

    $line = $handler->parseWebhook(gameOpsTmt2Fixture('chat'), $sides);
    $team = $handler->parseWebhook([...gameOpsTmt2Fixture('chat'), 'isTeamChat' => true], $sides);
    $console = $handler->parseWebhook([...gameOpsTmt2Fixture('chat'), 'player' => null, 'message' => '[Web] alpha1: gg'], $sides);

    expect($line?->kind)->toBe(HandlerReportKind::ChatLine)
        ->and($line->chat)->toBe(['steam_id64' => '76561198000000001', 'player_name' => 'alpha1', 'message' => 'glhf', 'team_chat' => false])
        ->and($line->occurredAt->toIso8601String())->toBe('2026-11-21T18:30:00+00:00')
        ->and($team?->chat['team_chat'])->toBeTrue()
        ->and($console?->chat['steam_id64'])->toBe('')
        ->and(HandlerReport::ofArray($line->toArray())->chat)->toBe($line->chat)
        ->and(HandlerReport::ofArray(gameChatInReport()->toArray())->kind)->toBe(HandlerReportKind::ChatLine);
});

it('drops team chat, console lines, commands and empty lines and keeps the rest', function (array $chat, ?string $outcome): void {
    expect(ChatLineFilter::accept(gameChatInReport($chat)))->toBe($outcome);
})->with([
    'all chat' => [[], null],
    'team chat' => [['team_chat' => true], 'dropped_team'],
    'console, e.g. a relayed [Web] line coming back' => [['steam_id64' => '', 'player_name' => '', 'message' => '[Web] alpha1: gg'], 'dropped_console'],
    'TMT2 command' => [['message' => '.ready'], 'dropped_command'],
    'plugin command' => [['message' => '!gg'], 'dropped_command'],
    'command behind spaces' => [['message' => '   .pause'], 'dropped_command'],
    'empty after trim' => [['message' => "  \n "], 'dropped_empty'],
]);

it('keeps every report that is not a chat line', function (): void {
    $progress = new HandlerReport(HandlerReportKind::Progress, [], null, [], CarbonImmutable::now());

    expect(ChatLineFilter::accept($progress))->toBeNull();
});

it('queues a kept line as a chat report and a dropped one as progress without its text, counting the drop', function (): void {
    Queue::fake([HandleHandlerWebhook::class]);
    $session = gameChatInSession();

    gameChatInPost($session)->assertOk();
    gameChatInPost($session, ['isTeamChat' => true, 'message' => 'rush b secret', 'timestamp' => '2026-11-21T18:30:01.000Z'])->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, 2);
    Queue::assertPushed(HandleHandlerWebhook::class, function (HandleHandlerWebhook $job): bool {
        $report = HandlerReport::ofArray($job->report);

        return $report->kind === HandlerReportKind::ChatLine && $report->chat['message'] === 'glhf';
    });
    Queue::assertPushed(HandleHandlerWebhook::class, fn (HandleHandlerWebhook $job): bool => HandlerReport::ofArray($job->report)->kind === HandlerReportKind::Progress
        && ! str_contains(json_encode($job->report, JSON_THROW_ON_ERROR), 'rush b'));

    expect(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="in",outcome="dropped_team"} 1');
});

it('queues two lines said in the same millisecond as two reports', function (): void {
    Queue::fake([HandleHandlerWebhook::class]);
    $session = gameChatInSession();

    gameChatInPost($session, ['message' => 'gl'])->assertOk();
    gameChatInPost($session, ['message' => 'hf'])->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, 2);
});

it('announces a line of a live session with the linked account and the in-game name cut to 64', function (): void {
    Event::fake([GameChatReceived::class]);
    $session = gameChatInSession();
    $userId = (string) Str::ulid();
    $session->forceFill(['sides' => [
        ['entrant_id' => '01JENTRANTA000000000000000', 'name' => 'Alpha', 'member_user_ids' => [$userId]],
        ['entrant_id' => '01JENTRANTB000000000000000', 'name' => 'Bravo', 'member_user_ids' => []],
    ]])->save();
    gameOpsLinkSteam($userId, '76561198000000001');

    gameChatInPost($session, ['player' => ['steamId64' => '76561198000000001', 'name' => str_repeat('n', 80)]])->assertOk();

    Event::assertDispatched(GameChatReceived::class, fn (GameChatReceived $event): bool => $event->matchId === $session->competition_match_id
        && $event->brandId === $session->brand_id
        && $event->sessionId === $session->id
        && $event->userId === $userId
        && $event->playerName === str_repeat('n', 64)
        && $event->message === 'glhf'
        && $event->saidAt === '2026-11-21T18:30:00.000000+00:00');
    Event::assertDispatchedTimes(GameChatReceived::class, 1);

    expect(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="in",outcome="relayed"} 1');
});

it('names no account for a linked SteamID whose owner is not on the match roster (#430)', function (): void {
    Event::fake([GameChatReceived::class]);
    $session = gameChatInSession();
    gameOpsLinkSteam((string) Str::ulid(), '76561198000000001');

    gameChatInPost($session)->assertOk();

    Event::assertDispatched(GameChatReceived::class, fn (GameChatReceived $event): bool => $event->userId === null && $event->playerName === 'alpha1');
});

it('announces an unlinked player without an account, and a line while the match is being configured', function (): void {
    Event::fake([GameChatReceived::class]);
    $session = gameChatInSession(MatchSessionState::Configuring);

    gameChatInPost($session)->assertOk();

    Event::assertDispatched(GameChatReceived::class, fn (GameChatReceived $event): bool => $event->userId === null && $event->playerName === 'alpha1');
});

it('drops a line of a session that is not running, counts it and keeps no text on the session', function (): void {
    Event::fake([GameChatReceived::class]);
    $session = gameChatInSession(MatchSessionState::Waiting);

    HandleHandlerWebhook::dispatch((string) $session->getKey(), gameChatInReport()->toArray());

    Event::assertNotDispatched(GameChatReceived::class);
    expect($session->refresh()->result)->toBeNull()
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="in",outcome="dropped_not_live"} 1');
});

it('never echoes a relayed line: TMT2\'s own say comes back as console chat and is dropped', function (): void {
    Event::fake([GameChatReceived::class]);
    $session = gameChatInSession();

    gameChatInPost($session, ['player' => null, 'message' => '[Web] alpha1: gg'])->assertOk();

    Event::assertNotDispatched(GameChatReceived::class);
    expect(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="in",outcome="dropped_console"} 1');
});

it('gives two different chat reports of the same millisecond different unique ids, and an identical report the same one', function (): void {
    $session = gameChatInSession();

    $job = fn (array $chat): HandleHandlerWebhook => new HandleHandlerWebhook((string) $session->getKey(), gameChatInReport($chat)->toArray());

    expect($job(['message' => 'gl'])->uniqueId())->not->toBe($job(['message' => 'hf'])->uniqueId())
        ->and($job(['message' => 'gl'])->uniqueId())->toBe($job(['message' => 'gl'])->uniqueId());
});

it('drops a chat line without a usable timestamp and counts it, so a redelivery cannot become a second line', function (?string $timestamp): void {
    Queue::fake([HandleHandlerWebhook::class]);
    $session = gameChatInSession();

    gameChatInPost($session, ['timestamp' => $timestamp])->assertOk();

    Queue::assertPushed(HandleHandlerWebhook::class, fn (HandleHandlerWebhook $job): bool => HandlerReport::ofArray($job->report)->kind === HandlerReportKind::Progress
        && ! str_contains(json_encode($job->report, JSON_THROW_ON_ERROR), 'glhf'));
    expect(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="in",outcome="failed"} 1');
})->with(['missing' => [null], 'empty' => [''], 'garbage' => ['not a time']]);

it('takes no session row lock for a chat line and still counts it as a sign of life (#430)', function (): void {
    Event::fake([GameChatReceived::class]);
    $session = gameChatInSession();
    $session->forceFill(['last_handler_seen_at' => now()->subMinutes(3), 'handler_misses' => 2])->save();

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    gameChatInPost($session)->assertOk();

    expect(collect($statements)->filter(fn (string $sql): bool => str_contains(strtolower($sql), 'for update'))->all())->toBe([])
        ->and($session->refresh()->last_handler_seen_at?->diffInSeconds(now(), true))->toBeLessThan(5.0)
        ->and($session->handler_misses)->toBe(0);
    Event::assertDispatchedTimes(GameChatReceived::class, 1);
});

it('lets a chat line recover a session flagged unhealthy (#430)', function (): void {
    Event::fake([GameChatReceived::class]);
    $session = gameChatInSession();
    $session->forceFill(['unhealthy_since' => now()->subMinutes(3), 'last_handler_seen_at' => now()->subMinutes(15)])->save();

    gameChatInPost($session)->assertOk();

    expect($session->refresh()->unhealthy_since)->toBeNull();
});

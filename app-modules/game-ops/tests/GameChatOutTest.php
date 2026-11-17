<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as LimiterBase;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Konventix\Community\Events\MatchRoomMessagePosted;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Jobs\RelayChatLine;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * Web → game (spec A4.2, D-CHT-07): a web line of a match room whose
 * session is live on TMT2 is said in the server as `[Web] <handle>: <text>`
 * (`[Orga]` for the desk), sanitised, at most 1 per 2 s and 20 per minute
 * per session; one retry after 3 s, then dropped and counted. Nothing here
 * touches the session's state.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    $this->handler = gameOpsFakeHandler();
    $this->session = MatchSession::factory()->live()->create();
    // The action hands the handler the brand's connection of its kind (A4, #782); no connection, nothing is said.
    gameOpsTmt2Connection();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function gameChatOutPosted(MatchSession $session, array $overrides = []): MatchRoomMessagePosted
{
    return new MatchRoomMessagePosted(...[
        'matchId' => $session->competition_match_id,
        'brandId' => $session->brand_id,
        'roomId' => (string) Str::ulid(),
        'messageId' => (string) Str::ulid(),
        'authorHandle' => 'alpha1',
        'isStaff' => false,
        'body' => 'gg',
        ...$overrides,
    ]);
}

it('says a web line as [Web] and a desk line as [Orga]', function (): void {
    event(gameChatOutPosted($this->session));
    $this->travel(3)->seconds();
    event(gameChatOutPosted($this->session, ['authorHandle' => 'desk1', 'isStaff' => true, 'body' => 'start in 5']));

    expect(array_column($this->handler->said, 'line'))->toBe(['[Web] alpha1: gg', '[Orga] desk1: start in 5'])
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="relayed"} 2')
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_relay_seconds_count 2');
});

it('sanitises before it queues, so a crafted line reaches the job as plain text', function (): void {
    event(gameChatOutPosted($this->session, ['body' => "\"; quit\nexec x", 'authorHandle' => 'a";b']));

    expect(array_column($this->handler->said, 'line'))->toBe(['[Web] ab: quitexec x']);
});

it('skips a match whose session is not live, a session without a TMT2 match, and a brand without GameOps', function (): void {
    $configuring = MatchSession::factory()->configuring()->create();
    $manual = MatchSession::factory()->live()->create(['handler_match_id' => null]);

    event(gameChatOutPosted($configuring));
    event(gameChatOutPosted($manual));

    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));
    event(gameChatOutPosted($this->session));

    expect($this->handler->said)->toBe([])
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="skipped_not_live"} 2');
});

it('drops a line with nothing safe to say', function (): void {
    event(gameChatOutPosted($this->session, ['body' => str_repeat('😀', 50)]));

    expect($this->handler->said)->toBe([])
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="dropped_empty"} 1');
});

it('relays at most one line per two seconds per session; the web line stays, the excess is counted', function (): void {
    event(gameChatOutPosted($this->session, ['body' => 'one']));
    event(gameChatOutPosted($this->session, ['body' => 'two']));
    $this->travel(2)->seconds();
    event(gameChatOutPosted($this->session, ['body' => 'three']));

    expect(array_column($this->handler->said, 'line'))->toBe(['[Web] alpha1: one', '[Web] alpha1: three'])
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="throttled"} 1');
});

it('relays at most twenty lines a minute per session', function (): void {
    for ($i = 1; $i <= 21; $i++) {
        event(gameChatOutPosted($this->session, ['body' => "line {$i}"]));
        $this->travel(2100)->milliseconds();
    }

    expect($this->handler->said)->toHaveCount(20)
        ->and(end($this->handler->said)['line'])->toBe('[Web] alpha1: line 20');
});

it('lets a throttled line spend nothing of either window', function (): void {
    config()->set('game-ops.chat.relay_per_minute', 2);

    // One relayed, one throttled by the two-second window, then a minute
    // later (new windows) the same again.
    event(gameChatOutPosted($this->session, ['body' => 'one']));
    event(gameChatOutPosted($this->session, ['body' => 'burst']));

    $short = 'game-ops:chat-relay:2s:'.$this->session->id;
    $minute = 'game-ops:chat-relay:60s:'.$this->session->id;

    expect(RateLimiter::attempts($short))->toBe(1)
        ->and(RateLimiter::attempts($minute))->toBe(1);

    // The minute window is full after the second line; the line it throttles
    // hands its two-second hit back (the window is empty again).
    $this->travel(2100)->milliseconds();
    event(gameChatOutPosted($this->session, ['body' => 'two']));
    $this->travel(2100)->milliseconds();
    event(gameChatOutPosted($this->session, ['body' => 'three']));

    expect(RateLimiter::attempts($short))->toBe(0)
        ->and(RateLimiter::attempts($minute))->toBe(2)
        ->and(array_column($this->handler->said, 'line'))->toBe(['[Web] alpha1: one', '[Web] alpha1: two']);
});

it('decides on the count its own hit returns, so a peer worker that took the slot in between leaves the line throttled', function (): void {
    // Another queue worker's hit lands between our look and our hit: the
    // counter our own hit returns is already over the limit. Look-then-hit
    // would say the line anyway; hit-then-compare must not.
    RateLimiter::swap(new class(app('cache.store')) extends LimiterBase
    {
        public function hit($key, $decaySeconds = 60)
        {
            if (str_contains($key, ':2s:')) {
                parent::hit($key, $decaySeconds);
            }

            return parent::hit($key, $decaySeconds);
        }
    });

    event(gameChatOutPosted($this->session, ['body' => 'one']));

    expect($this->handler->said)->toBe([])
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="throttled"} 1');
});

it('retries a failed line once after three seconds, then drops and counts it', function (): void {
    $this->handler->sayOutcomes = [SayOutcome::Failed, SayOutcome::Failed];
    $relay = new RelayChatLine($this->session->id, (string) Str::ulid(), '[Web] alpha1: gg');

    $first = Mockery::mock(Job::class);
    $first->shouldReceive('attempts')->andReturn(1);
    $first->shouldReceive('release')->once()->with(3);
    $relay->setJob($first);
    $relay->handle(app(ActionDispatcher::class));

    $second = Mockery::mock(Job::class);
    $second->shouldReceive('attempts')->andReturn(2);
    $second->shouldNotReceive('release');
    $relay->setJob($second);
    $relay->handle(app(ActionDispatcher::class));

    expect($this->handler->said)->toHaveCount(2)
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Live)
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="failed"} 1');
});

it('does not say a queued line once the brand switched GameOps off', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));
    $relay = new RelayChatLine($this->session->id, (string) Str::ulid(), '[Web] alpha1: gg');
    $relay->handle(app(ActionDispatcher::class));

    expect($this->handler->said)->toBe([])
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="skipped_not_live"} 1');
});

it('counts a failure before the call (the session lookup, the gate) as failed and reports it without the line', function (): void {
    $reported = [];
    $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported): void {
        $reported[] = $e;
    });
    $this->mock(ModuleGate::class)->shouldReceive('isActiveForBrand')->andThrow(new RuntimeException('db said: secret-line-4711'));
    $relay = new RelayChatLine($this->session->id, (string) Str::ulid(), '[Web] alpha1: secret-line-4711');
    $relay->handle(app(ActionDispatcher::class));

    expect(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="failed"} 1')
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->getMessage())->not->toContain('secret-line-4711');
});

it('counts any throwable of the call as failed, reports it without the line and never fails the session', function (): void {
    $reported = [];
    $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported): void {
        $reported[] = $e;
    });
    $this->handler->failNext(new RuntimeException('rcon said: secret-line-4711'));
    $relay = new RelayChatLine($this->session->id, (string) Str::ulid(), '[Web] alpha1: secret-line-4711');

    $job = Mockery::mock(Job::class);
    $job->shouldReceive('attempts')->andReturn(1);
    $job->shouldNotReceive('release');
    $relay->setJob($job);
    $relay->handle(app(ActionDispatcher::class));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Live)
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="failed"} 1')
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->getMessage())->not->toContain('secret-line-4711')
        ->and($reported[0]->getPrevious())->toBeNull();
});

it('carries only the session, the message id and the sanitised line on the queue', function (): void {
    $relay = new RelayChatLine($this->session->id, '01JMESSAGE0000000000000000', '[Web] alpha1: gg');

    // What the class adds on top of Queueable's own properties and its retry
    // setting.
    $bare = new class
    {
        use Queueable;
    };
    $own = array_diff(array_keys(get_object_vars($relay)), array_keys(get_object_vars($bare)), ['tries']);

    // An added property (a handle, a token, the session model) fails here.
    expect(array_values($own))->toEqualCanonicalizing(['sessionId', 'messageId', 'line'])
        ->and($relay->queue)->toBe('game-ops');
});

it('is unique per session and message, so one posted line is said once', function (): void {
    $first = new RelayChatLine($this->session->id, '01JMESSAGE0000000000000000', '[Web] alpha1: gg');
    $again = new RelayChatLine($this->session->id, '01JMESSAGE0000000000000000', '[Web] alpha1: gg');
    $other = new RelayChatLine($this->session->id, '01JMESSAGE0000000000000001', '[Web] alpha1: gg');

    expect($first->uniqueId())->toBe($this->session->id.':01JMESSAGE0000000000000000')
        ->and($again->uniqueId())->toBe($first->uniqueId())
        ->and($other->uniqueId())->not->toBe($first->uniqueId());
});

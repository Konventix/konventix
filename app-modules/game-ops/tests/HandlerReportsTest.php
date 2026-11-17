<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\GameOps\Actions\FlagUnhealthy;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Events\SessionRecovered;
use Konventix\GameOps\Events\SessionUnhealthy;
use Konventix\GameOps\Jobs\HandleHandlerWebhook;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\HandlerState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    $this->handler = gameOpsFakeHandler();
    $this->session = MatchSession::factory()->live()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $this->deployment = Deployment::factory()->inUse()->create(['match_session_id' => $this->session->id]);
    [$this->a, $this->b] = array_column($this->session->sides, 'entrant_id');
    Event::fake([MatchSessionResultReported::class, SessionUnhealthy::class, SessionRecovered::class, DeploymentDestroyed::class]);
});

/**
 * @param  array<string, int>  $scores
 * @param  list<array{name: string, scores: array<string, int>}>  $maps
 * @return array<string, mixed>
 */
function gameOpsReport(HandlerReportKind $kind, array $scores = [], ?string $winner = null, array $maps = [], ?CarbonImmutable $at = null): array
{
    return (new HandlerReport($kind, $scores, $winner, $maps, $at ?? CarbonImmutable::now()))->toArray();
}

it('records the final score, ends the session, reports the result and returns the server', function (): void {
    $maps = [['name' => 'de_mirage', 'scores' => [$this->a => 13, $this->b => 9]]];

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a, $maps));

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Ended)
        ->and($this->session->ended_at)->not->toBeNull()
        ->and($this->session->result['scores'])->toBe([$this->a => 1, $this->b => 0])
        ->and($this->session->result['winner_entrant_id'])->toBe($this->a)
        ->and($this->session->result['maps'])->toBe($maps)
        ->and($this->provider->released)->toBe([$this->deployment->lease_id])
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Released);

    Event::assertDispatched(MatchSessionResultReported::class, fn (MatchSessionResultReported $e): bool => $e->competitionMatchId === $this->session->competition_match_id
        && $e->scores === [$this->a => 1, $this->b => 0]
        && $e->winnerEntrantId === $this->a
        && $e->maps === $maps);
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
});

it('keeps map results while the match runs', function (): void {
    $before = $this->session->last_handler_seen_at;
    $this->travel(2)->minutes();

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MapEnd, maps: [['name' => 'de_nuke', 'scores' => [$this->a => 13, $this->b => 11]]]));

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Live)
        ->and($this->session->result['maps'])->toBe([['name' => 'de_nuke', 'scores' => [$this->a => 13, $this->b => 11]]])
        ->and($this->session->last_handler_seen_at?->greaterThan($before))->toBeTrue();
    Event::assertNotDispatched(MatchSessionResultReported::class);
});

it('treats a progress report as a sign of life', function (): void {
    $this->session->forceFill(['unhealthy_since' => now()->subMinutes(3), 'last_handler_seen_at' => now()->subMinutes(15)])->save();

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::Progress));

    $this->session->refresh();
    expect($this->session->unhealthy_since)->toBeNull()
        ->and($this->session->last_handler_seen_at?->diffInSeconds(now(), true))->toBeLessThan(5.0)
        ->and($this->session->state)->toBe(MatchSessionState::Live);
    Event::assertDispatchedTimes(SessionRecovered::class, 1);
});

it('keeps a report for a session that is no longer live and changes nothing else', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Ended])->save();

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 0, $this->b => 1], $this->b));

    $this->session->refresh();
    expect($this->session->result['late_reports'])->toHaveCount(1)
        ->and($this->session->result['late_reports'][0]['winnerEntrantId'])->toBe($this->b)
        ->and($this->provider->released)->toBe([]);
    Event::assertNotDispatched(MatchSessionResultReported::class);
});

it('hands a match stopped in TMT2 to the desk and returns its server', function (): void {
    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::Stopped));

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::HandlerLost)
        ->and($this->session->failure_detail)->toBe('The match was stopped in TMT2.')
        ->and($this->provider->released)->toBe([$this->deployment->lease_id])
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Released);
    Event::assertNotDispatched(MatchSessionResultReported::class);
});

it('flags a silent live session unhealthy once', function (): void {
    gameOpsDispatch(FlagUnhealthy::class, $this->session);
    gameOpsDispatch(FlagUnhealthy::class, $this->session);

    expect($this->session->refresh()->unhealthy_since)->not->toBeNull();
    Event::assertDispatchedTimes(SessionUnhealthy::class, 1);
});

it('never lets a queued map end swallow the match end behind it', function (): void {
    $at = CarbonImmutable::parse('2026-10-05T20:00:00Z');
    $mapEnd = new HandleHandlerWebhook($this->session->id, gameOpsReport(HandlerReportKind::MapEnd, at: $at));
    $matchEnd = new HandleHandlerWebhook($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, at: $at));

    expect($mapEnd->uniqueId())->not->toBe($matchEnd->uniqueId());
});

it('queues only the normalised report, never a raw handler body', function (): void {
    $job = new HandleHandlerWebhook($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a));

    expect(array_keys($job->report))->toEqualCanonicalizing(array_keys(gameOpsReport(HandlerReportKind::Progress)))
        ->and(serialize($job))->not->toContain('rconPassword');
});

it('stops TMT2 and returns the server when the desk records the result by hand', function (): void {
    event(new MatchFinished($this->session->competition_match_id, $this->session->competition_id, $this->brand->id, $this->a, [$this->a => 2, $this->b => 0], now()->toIso8601String()));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Ended)
        ->and($this->handler->aborted)->toBe([$this->session->handler_match_id])
        ->and($this->provider->released)->toBe([$this->deployment->lease_id]);
});

it('cancels a session that never went live when its match finishes by hand', function (): void {
    $waiting = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);

    event(new MatchFinished($waiting->competition_match_id, $waiting->competition_id, $this->brand->id, null, [], now()->toIso8601String()));

    expect($waiting->refresh()->state)->toBe(MatchSessionState::Cancelled)
        ->and($this->handler->aborted)->toBe([]);
});

it('cancels the session and returns its server when Competition retracts the match', function (): void {
    event(new MatchCancelled($this->session->competition_match_id, $this->session->competition_id, $this->brand->id, 'redrawn', now()->toIso8601String()));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Cancelled)
        ->and($this->handler->aborted)->toBe([$this->session->handler_match_id])
        ->and($this->provider->released)->toBe([$this->deployment->lease_id]);
});

it('ignores Competition events while the module is off for the brand', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    event(new MatchFinished($this->session->competition_match_id, $this->session->competition_id, $this->brand->id, $this->a, [], now()->toIso8601String()));
    event(new MatchCancelled($this->session->competition_match_id, $this->session->competition_id, $this->brand->id, 'redrawn', now()->toIso8601String()));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->provider->released)->toBe([]);
});

it('returns the held server of a failed session when its match finishes by hand', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ConfigureFailed])->save();

    event(new MatchFinished($this->session->competition_match_id, $this->session->competition_id, $this->brand->id, $this->a, [$this->a => 1, $this->b => 0], now()->toIso8601String()));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Cancelled)
        ->and($this->provider->released)->toBe([$this->deployment->lease_id])
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Released);
});

it('leaves an ended session alone when Competition voids its match, and a replay reopens it', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Ended, 'ended_at' => now()])->save();

    event(new MatchCancelled($this->session->competition_match_id, $this->session->competition_id, $this->brand->id, 'voided', now()->toIso8601String()));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Ended)
        ->and($this->provider->released)->toBe([])
        ->and($this->handler->aborted)->toBe([]);

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $this->session->competition_match_id,
        'competitionId' => $this->session->competition_id,
        'eventId' => $this->session->event_id,
    ]));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($this->session->attempt)->toBe(2);
});

it('does nothing for a report of an unknown session', function (): void {
    HandleHandlerWebhook::dispatch((string) Str::ulid(), gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a));

    Event::assertNotDispatched(MatchSessionResultReported::class);
});

it('keeps two same-kind reports that differ only in microseconds distinct', function (): void {
    $first = new HandleHandlerWebhook($this->session->id, gameOpsReport(HandlerReportKind::MapEnd, at: CarbonImmutable::parse('2026-10-05T20:00:00.123456Z')));
    $second = new HandleHandlerWebhook($this->session->id, gameOpsReport(HandlerReportKind::MapEnd, at: CarbonImmutable::parse('2026-10-05T20:00:00.654321Z')));

    expect($first->uniqueId())->not->toBe($second->uniqueId())
        ->and($first->uniqueId())->toContain('.123456');
});

it('does not stack middleware that could burn a match end retry', function (): void {
    expect(method_exists(HandleHandlerWebhook::class, 'middleware'))->toBeFalse();
});

it('drops a progress report of a session that is not live', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Ended])->save();

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::Progress));

    expect($this->session->refresh()->result)->toBeNull();
});

it('lists a replayed map end once', function (): void {
    $map = ['name' => 'de_nuke', 'scores' => [$this->a => 13, $this->b => 11]];

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MapEnd, maps: [$map], at: CarbonImmutable::parse('2026-10-05T20:00:00Z')));
    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MapEnd, maps: [$map], at: CarbonImmutable::parse('2026-10-05T20:00:01Z')));

    expect($this->session->refresh()->result['maps'])->toBe([$map]);
});

it('does not announce a recovery right before the match ends', function (): void {
    $this->session->forceFill(['unhealthy_since' => now()->subMinutes(3)])->save();

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Ended)
        ->and($this->session->unhealthy_since)->toBeNull();
    Event::assertNotDispatched(SessionRecovered::class);
});

it('records a replayed match end once and reports the stored result to Competition again (RUN-06)', function (): void {
    $maps = [['name' => 'de_mirage', 'scores' => [$this->a => 13, $this->b => 9]]];
    $report = gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a, $maps, CarbonImmutable::parse('2026-10-05T20:00:00Z'));

    HandleHandlerWebhook::dispatch($this->session->id, $report);
    $result = $this->session->refresh()->result;
    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->b => 0, $this->a => 1], $this->a, [], CarbonImmutable::parse('2026-10-05T20:00:07Z')));

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Ended)
        ->and($this->session->result)->toBe($result)
        ->and($this->provider->released)->toBe([$this->deployment->lease_id]);
    // Both times the stored result, word for word: Competition recognises the second.
    Event::assertDispatchedTimes(MatchSessionResultReported::class, 2);
    Event::assertDispatched(MatchSessionResultReported::class, fn (MatchSessionResultReported $e): bool => $e->scores === [$this->a => 1, $this->b => 0]
        && $e->winnerEntrantId === $this->a
        && $e->maps === $maps
        && $e->reportedAt === '2026-10-05T20:00:00+00:00');
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
});

it('parks a replayed match end with another score instead of reporting it', function (): void {
    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a));
    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 0, $this->b => 1], $this->b));

    $this->session->refresh();
    expect($this->session->result['scores'])->toBe([$this->a => 1, $this->b => 0])
        ->and($this->session->result['late_reports'])->toHaveCount(1);
    Event::assertDispatchedTimes(MatchSessionResultReported::class, 1);
});

it('records one result when the reconcile reads it first and the webhook arrives after (D-GOP-34)', function (): void {
    $maps = [['name' => 'de_mirage', 'scores' => [$this->a => 13, $this->b => 9]]];
    // The reconcile reads the lease first: Spawnpoint still holds it.
    $this->provider->setStatus((string) $this->deployment->lease_id, FakeServerProvider::readyLease((string) $this->deployment->lease_id));
    $this->handler->setState((string) $this->session->handler_match_id, new HandlerState(true, 'FINISHED', finished: true));
    $this->handler->setResult((string) $this->session->handler_match_id, new HandlerReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a, $maps, CarbonImmutable::now()));

    $this->artisan('game-ops:reconcile')->assertSuccessful();
    $result = $this->session->refresh()->result;
    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a, $maps));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Ended)
        ->and($this->session->result)->toBe($result)
        ->and($this->handler->resultCalls)->toBe([$this->session->handler_match_id])
        ->and($this->provider->released)->toBe([$this->deployment->lease_id]);
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
    Event::assertNotDispatched(MatchSessionResultReported::class, fn (MatchSessionResultReported $e): bool => $e->scores !== [$this->a => 1, $this->b => 0] || $e->winnerEntrantId !== $this->a);
});

it('records one result when the webhook arrives first and never reads it from TMT2 (D-GOP-34)', function (): void {
    $this->handler->setState((string) $this->session->handler_match_id, new HandlerState(true, 'FINISHED', finished: true));
    $this->handler->setResult((string) $this->session->handler_match_id, new HandlerReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a, [], CarbonImmutable::now()));

    HandleHandlerWebhook::dispatch($this->session->id, gameOpsReport(HandlerReportKind::MatchEnd, [$this->a => 1, $this->b => 0], $this->a));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Ended)
        ->and($this->handler->resultCalls)->toBe([]);
    Event::assertDispatchedTimes(MatchSessionResultReported::class, 1);
});

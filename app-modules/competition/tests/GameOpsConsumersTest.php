<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\DeskMatchData;
use Konventix\Competition\Desk\TournamentDesk;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Listeners\ProjectSessionState;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchServer;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Events\SessionRecovered;
use Konventix\GameOps\Events\SessionUnhealthy;
use Konventix\Platform\Models\Brand;

/**
 * Competition's side of GameOps (spec §9.4, board design §8.4): GameOps
 * reports what a server and a handler did; Competition decides what that
 * means for the match. Every listener is gated on `competition` for the
 * event's brand and is idempotent — GameOps' events can be redelivered.
 *
 * Competition never imports a GameOps class outside `Events\`
 * (`GameOpsBoundaryTest`); this file builds GameOps' events by hand, the
 * way GameOps would emit them.
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 18:00:00');
});

/**
 * A running single-elimination competition of four, its first match
 * scheduled, and the module on for the brand.
 *
 * @return array{0: CompetitionMatch, 1: array<int, string>}
 */
function gameOpsConsumersMatch(bool $active = true): array
{
    $brand = test()->withBrand();

    if ($active) {
        test()->activateModule('competition', $brand);
    }

    [$competition] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);
    $competition->forceFill(['status' => CompetitionStatus::Running])->save();

    $match = competitionMatchAt($stage, 1, 1);
    $match->forceFill(['state' => MatchState::Scheduled, 'scheduled_at' => now()->addMinutes(10)])->save();

    return [$match->refresh(), competitionSidesOf($match)];
}

function gameOpsConsumersLive(CompetitionMatch $match, string $startedAt = '2026-11-21T18:05:00+00:00'): MatchSessionLive
{
    return new MatchSessionLive(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        deploymentId: '01JDEPLOYMENT0000000000000',
        connectHost: '10.99.142.111',
        connectPort: 27015,
        tvPort: 27020,
        serverPassword: 'sxlan-4711',
        startedAt: $startedAt,
    );
}

/**
 * @return list<string>
 */
function gameOpsConsumersHistory(CompetitionMatch $match): array
{
    return MatchHistoryEntry::withoutBrandScope()
        ->where('competition_match_id', $match->id)
        ->orderBy('created_at')
        ->orderBy('id')
        ->pluck('kind')
        ->map(fn ($kind): string => $kind instanceof MatchHistoryKind ? $kind->value : (string) $kind)
        ->all();
}

it('starts the match at the session\'s own instant and keeps the server for the players', function (): void {
    [$match] = gameOpsConsumersMatch();

    event(gameOpsConsumersLive($match));

    $match->refresh();
    $server = MatchServer::withoutBrandScope()->where('match_id', $match->id)->sole();

    expect($match->state)->toBe(MatchState::Live)
        ->and($match->started_at?->toIso8601String())->toBe('2026-11-21T18:05:00+00:00')
        ->and($server->connect_host)->toBe('10.99.142.111')
        ->and($server->connect_port)->toBe(27015)
        ->and($server->tv_port)->toBe(27020)
        ->and($server->server_password)->toBe('sxlan-4711')
        ->and($server->session_state)->toBe('live')
        ->and(gameOpsConsumersHistory($match))->toContain('session_live', 'started');
});

it('stores the server password encrypted', function (): void {
    [$match] = gameOpsConsumersMatch();

    event(gameOpsConsumersLive($match));

    $raw = DB::table('competition_match_servers')->where('match_id', $match->id)->value('server_password');

    expect($raw)->not->toBe('sxlan-4711')
        ->and($raw)->not->toContain('sxlan-4711');
});

it('leaves a match the desk already started alone, and writes session_live once per session start', function (): void {
    [$match] = gameOpsConsumersMatch();
    $match->forceFill(['state' => MatchState::Live, 'started_at' => '2026-11-21 17:58:00'])->save();

    event(gameOpsConsumersLive($match));
    event(gameOpsConsumersLive($match));

    expect($match->refresh()->started_at?->toIso8601String())->toBe('2026-11-21T17:58:00+00:00')
        ->and(array_count_values(gameOpsConsumersHistory($match))['session_live'] ?? 0)->toBe(1);
});

it('does nothing at all while the brand has competition switched off', function (): void {
    [$match] = gameOpsConsumersMatch(active: false);

    event(gameOpsConsumersLive($match));

    expect($match->refresh()->state)->toBe(MatchState::Scheduled)
        ->and(MatchServer::withoutBrandScope()->count())->toBe(0);
});

it('records a handler result directly and finishes the match once (D-CMP-11, D-CMP-12)', function (): void {
    Event::fake([MatchFinished::class]);
    [$match, $sides] = gameOpsConsumersMatch();
    [$a, $b] = array_values($sides);
    event(gameOpsConsumersLive($match));

    $report = new MatchSessionResultReported(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        scores: [$a => 2, $b => 1],
        winnerEntrantId: $a,
        maps: [],
        reportedAt: '2026-11-21T19:42:10+00:00',
    );

    event($report);
    event($report);

    $match->refresh();

    expect($match->state)->toBe(MatchState::Finished)
        ->and($match->winner_entrant_id)->toBe($a)
        ->and(gameOpsConsumersHistory($match))->toContain('recorded')
        ->and(gameOpsConsumersHistory($match))->not->toContain('session_failed');
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('keeps a result for a match that is not running as a note for the desk, never as the result', function (): void {
    [$match, $sides] = gameOpsConsumersMatch();
    [$a, $b] = array_values($sides);
    $match->forceFill(['state' => MatchState::Cancelled])->save();

    event(new MatchSessionResultReported(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        scores: [$a => 2, $b => 0],
        winnerEntrantId: $a,
        maps: [],
        reportedAt: '2026-11-21T19:42:10+00:00',
    ));

    $note = MatchHistoryEntry::withoutBrandScope()
        ->where('competition_match_id', $match->id)
        ->where('kind', MatchHistoryKind::SessionFailed->value)
        ->sole();

    expect($match->refresh()->state)->toBe(MatchState::Cancelled)
        ->and($match->winner_entrant_id)->toBeNull()
        ->and($note->payload['scores'] ?? null)->toBe([1 => 2, 2 => 0])
        ->and($note->payload['note'] ?? '')->not->toBe('');
});

it('refuses a result whose sides are not the match\'s and notes it instead', function (): void {
    [$match, $sides] = gameOpsConsumersMatch();
    [$a] = array_values($sides);

    event(new MatchSessionResultReported(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        scores: [$a => 2, (string) Str::ulid() => 1],
        winnerEntrantId: $a,
        maps: [],
        reportedAt: '2026-11-21T19:42:10+00:00',
    ));

    expect($match->refresh()->state)->toBe(MatchState::Scheduled)
        ->and(gameOpsConsumersHistory($match))->toContain('session_failed');
});

it('shows the desk a failure, an unhealthy server and its recovery, and pings the board', function (): void {
    Event::fake([BoardInputChanged::class]);
    [$match] = gameOpsConsumersMatch();
    $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();

    $deskState = fn (): ?string => collect(app(TournamentDesk::class)->for($competition->fresh())->matches)
        ->firstWhere('id', $match->id)?->sessionState;

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'provisioning_failed', '2026-11-21T18:01:00+00:00'));
    $failed = $deskState();

    event(gameOpsConsumersLive($match));
    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:10:00+00:00', '2026-11-21T18:20:00+00:00'));
    $unhealthy = $deskState();

    event(new SessionRecovered('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:21:00+00:00'));
    $recovered = $deskState();

    expect($failed)->toBe('provisioning_failed')
        ->and($unhealthy)->toBe('unhealthy')
        ->and($recovered)->toBe('live')
        ->and(gameOpsConsumersHistory($match))->toContain('session_failed');
    Event::assertDispatched(BoardInputChanged::class, fn (BoardInputChanged $event): bool => $event->eventId === $competition->event_id);
});

it('does not let a late recovery paper over a failure', function (): void {
    [$match] = gameOpsConsumersMatch();

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'lease_expired', '2026-11-21T18:30:00+00:00'));
    event(new SessionRecovered('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:31:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBe('lease_expired');
});

it('shows every GameOps failure reason on the desk, with a note in the timeline', function (string $reason): void {
    [$match] = gameOpsConsumersMatch();
    $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, $reason, '2026-11-21T18:30:00+00:00'));

    $state = collect(app(TournamentDesk::class)->for($competition->fresh())->matches)->firstWhere('id', $match->id)?->sessionState;

    expect($state)->toBe($reason)
        ->and(ProjectSessionState::noteFor($reason))->not->toBeNull();
})->with(['provisioning_failed', 'configure_failed', 'missing_game_accounts', 'lease_expired', 'server_lost', 'handler_lost']);

it('forgets the address and the password once the server is gone', function (): void {
    [$match] = gameOpsConsumersMatch();
    event(gameOpsConsumersLive($match));

    event(new DeploymentDestroyed('01JDEPLOYMENT0000000000000', $match->id, $match->brand_id, '2026-11-21T20:00:00+00:00'));

    $server = MatchServer::withoutBrandScope()->where('match_id', $match->id)->sole();

    expect($server->connect_host)->toBeNull()
        ->and($server->connect_port)->toBeNull()
        ->and($server->server_password)->toBeNull()
        ->and($server->connectable())->toBeFalse()
        ->and($server->session_state)->toBe('live');
});

it('ignores an event for another brand\'s match', function (): void {
    [$match] = gameOpsConsumersMatch();

    event(new MatchSessionLive(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: (string) Str::ulid(),
        deploymentId: '01JDEPLOYMENT0000000000000',
        connectHost: '10.0.0.1',
        connectPort: 27015,
        tvPort: null,
        serverPassword: null,
        startedAt: '2026-11-21T18:05:00+00:00',
    ));

    expect(MatchServer::withoutBrandScope()->count())->toBe(0)
        ->and($match->refresh()->state)->toBe(MatchState::Scheduled);
});

function gameOpsConsumersLiveOn(CompetitionMatch $match, string $deploymentId, string $startedAt): MatchSessionLive
{
    return new MatchSessionLive(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        deploymentId: $deploymentId,
        connectHost: '10.99.142.112',
        connectPort: 27016,
        tvPort: null,
        serverPassword: 'second-pw',
        startedAt: $startedAt,
    );
}

it('keeps the live server when an earlier deployment is destroyed late', function (): void {
    [$match] = gameOpsConsumersMatch();
    event(gameOpsConsumersLive($match));
    event(gameOpsConsumersLiveOn($match, '01JDEPLOYMENT000000000000B', '2026-11-21T18:30:00+00:00'));

    event(new DeploymentDestroyed('01JDEPLOYMENT0000000000000', $match->id, $match->brand_id, '2026-11-21T18:31:00+00:00'));

    $server = MatchServer::withoutBrandScope()->where('match_id', $match->id)->sole();

    expect($server->connect_host)->toBe('10.99.142.112')
        ->and($server->server_password)->toBe('second-pw')
        ->and($server->deployment_id)->toBe('01JDEPLOYMENT000000000000B');

    event(new DeploymentDestroyed('01JDEPLOYMENT000000000000B', $match->id, $match->brand_id, '2026-11-21T19:00:00+00:00'));

    expect($server->refresh()->connectable())->toBeFalse();
});

it('does not let a redelivered or stale live event refill a destroyed server or undo a later state', function (): void {
    [$match] = gameOpsConsumersMatch();
    $live = gameOpsConsumersLive($match);
    event($live);
    event(new DeploymentDestroyed('01JDEPLOYMENT0000000000000', $match->id, $match->brand_id, '2026-11-21T20:00:00+00:00'));

    event($live);

    $server = MatchServer::withoutBrandScope()->where('match_id', $match->id)->sole();

    expect($server->connectable())->toBeFalse()
        ->and($server->server_password)->toBeNull();

    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:10:00+00:00', '2026-11-21T18:20:00+00:00'));
    event(gameOpsConsumersLiveOn($match, '01JDEPLOYMENT000000000000C', '2026-11-21T18:06:00+00:00'));

    $server->refresh();

    expect($server->session_state)->toBe('unhealthy')
        ->and($server->connectable())->toBeFalse()
        ->and(array_count_values(gameOpsConsumersHistory($match))['session_live'] ?? 0)->toBe(1);
});

it('still starts the match when an exactly redelivered live event follows a start that did not happen', function (): void {
    [$match] = gameOpsConsumersMatch();
    $live = gameOpsConsumersLive($match);
    event($live);
    $match->forceFill(['state' => MatchState::Scheduled, 'started_at' => null])->save();

    event($live);

    expect($match->refresh()->state)->toBe(MatchState::Live);
});

it('does not let a late unhealthy event stick after the recovery', function (): void {
    [$match] = gameOpsConsumersMatch();
    event(gameOpsConsumersLive($match));
    event(new SessionRecovered('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:21:00+00:00'));

    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:10:00+00:00', '2026-11-21T18:20:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBe('live');

    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:30:00+00:00', '2026-11-21T18:40:00+00:00'));
    event(new SessionRecovered('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:41:00+00:00'));
    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:30:00+00:00', '2026-11-21T18:40:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBe('live');
});

it('writes one session_failed row for a redelivered failure, and one for a second failure after a retry', function (): void {
    [$match] = gameOpsConsumersMatch();
    $failed = new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'provisioning_failed', '2026-11-21T18:01:00+00:00');

    event($failed);
    event($failed);

    expect(array_count_values(gameOpsConsumersHistory($match))['session_failed'] ?? 0)->toBe(1);

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'provisioning_failed', '2026-11-21T18:15:00+00:00'));

    expect(array_count_values(gameOpsConsumersHistory($match))['session_failed'] ?? 0)->toBe(2);
});

it('notes a rejected result once however often it is redelivered', function (): void {
    [$match, $sides] = gameOpsConsumersMatch();
    [$a, $b] = array_values($sides);
    $match->forceFill(['state' => MatchState::Cancelled])->save();

    $report = new MatchSessionResultReported('01JSESSION0000000000000000', $match->id, $match->brand_id, [$a => 2, $b => 0], $a, [], '2026-11-21T19:42:10+00:00');

    event($report);
    event($report);

    expect(array_count_values(gameOpsConsumersHistory($match))['session_failed'] ?? 0)->toBe(1);
});

it('refuses a result whose winner is neither side', function (): void {
    [$match, $sides] = gameOpsConsumersMatch();
    [$a, $b] = array_values($sides);

    event(new MatchSessionResultReported('01JSESSION0000000000000000', $match->id, $match->brand_id, [$a => 2, $b => 0], (string) Str::ulid(), [], '2026-11-21T19:42:10+00:00'));

    expect($match->refresh()->state)->toBe(MatchState::Scheduled)
        ->and($match->winner_entrant_id)->toBeNull()
        ->and(gameOpsConsumersHistory($match))->toContain('session_failed');
});

it('neither inserts a row nor pings the board for a recovery of a match with no server row', function (): void {
    [$match] = gameOpsConsumersMatch();
    Event::fake([BoardInputChanged::class]);

    event(new SessionRecovered('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:21:00+00:00'));

    expect(MatchServer::withoutBrandScope()->count())->toBe(0);
    Event::assertNotDispatched(BoardInputChanged::class);
});

it('does not ping the board when a recovery changes nothing visible', function (): void {
    [$match] = gameOpsConsumersMatch();
    event(gameOpsConsumersLive($match));
    Event::fake([BoardInputChanged::class]);

    event(new SessionRecovered('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:21:00+00:00'));

    Event::assertNotDispatched(BoardInputChanged::class);
});

it('notes a reported draw on an elimination stage for the desk instead of recording it', function (): void {
    Event::fake([MatchFinished::class]);
    [$match, $sides] = gameOpsConsumersMatch();
    [$a, $b] = array_values($sides);
    event(gameOpsConsumersLive($match));

    $report = new MatchSessionResultReported('01JSESSION0000000000000000', $match->id, $match->brand_id, [$a => 1, $b => 1], null, [], '2026-11-21T19:42:10+00:00');

    event($report);
    event($report);

    $note = MatchHistoryEntry::withoutBrandScope()
        ->where('competition_match_id', $match->id)
        ->where('kind', MatchHistoryKind::SessionFailed->value)
        ->sole();

    expect($match->refresh()->state)->toBe(MatchState::Live)
        ->and($match->winner_entrant_id)->toBeNull()
        ->and(gameOpsConsumersHistory($match))->not->toContain('recorded')
        ->and($note->payload['scores'] ?? null)->toBe([1 => 1, 2 => 1])
        ->and($note->payload['note'] ?? null)->toBe('The game server reported a draw, which this stage cannot have. It was not recorded.');
    Event::assertNotDispatched(MatchFinished::class);
});

it('clears the desk badge when GameOps closes the session, and pings the board once for it (#423)', function (): void {
    [$match] = gameOpsConsumersMatch();
    // Faked after the setup, whose own writes ping the board too.
    Event::fake([BoardInputChanged::class]);
    $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();
    $deskState = fn (): ?string => collect(app(TournamentDesk::class)->for($competition->fresh())->matches)
        ->firstWhere('id', $match->id)?->sessionState;

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'server_lost', '2026-11-21T18:01:00+00:00'));
    expect($deskState())->toBe('server_lost');

    event(new MatchSessionClosed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'abandoned', '2026-11-21T18:10:00+00:00'));

    expect($deskState())->toBeNull();
    // The failure's ping and the clearing ping; a second Closed changes nothing.
    Event::assertDispatchedTimes(BoardInputChanged::class, 2);

    event(new MatchSessionClosed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'abandoned', '2026-11-21T18:11:00+00:00'));

    Event::assertDispatchedTimes(BoardInputChanged::class, 2);
});

it('clears the badge when the match finishes or is cancelled, healthy or failed (#423)', function (string $how, string $state): void {
    [$match] = gameOpsConsumersMatch();
    $event = $how === 'finished'
        ? new MatchFinished($match->id, $match->competition_id, $match->brand_id, null, [], '2026-11-21T18:20:00+00:00')
        : new MatchCancelled($match->id, $match->competition_id, $match->brand_id, 'redrawn', '2026-11-21T18:20:00+00:00');

    if ($state === 'live') {
        event(gameOpsConsumersLive($match));
    } else {
        event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, $state, '2026-11-21T18:01:00+00:00'));
    }

    event($event);

    $server = MatchServer::withoutBrandScope()->where('match_id', $match->id)->sole();

    expect($server->session_state)->toBeNull()
        ->and($server->state_at?->toIso8601String())->toBe('2026-11-21T18:20:00+00:00');
})->with([
    'finished while live' => ['finished', 'live'],
    'finished after a failure' => ['finished', 'handler_lost'],
    'cancelled while live' => ['cancelled', 'live'],
    'cancelled after a failure' => ['cancelled', 'configure_failed'],
]);

it('does not let a late older failure re-badge a match whose session closed (#423)', function (): void {
    [$match] = gameOpsConsumersMatch();

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'server_lost', '2026-11-21T18:01:00+00:00'));
    event(new MatchSessionClosed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'abandoned', '2026-11-21T18:10:00+00:00'));
    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'configure_failed', '2026-11-21T18:05:00+00:00'));
    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:02:00+00:00', '2026-11-21T18:06:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBeNull()
        ->and(array_count_values(gameOpsConsumersHistory($match))['session_failed'] ?? 0)->toBe(1);
});

it('compares the session id: another session\'s close clears nothing, and a same-instant event of another session is ignored (#423)', function (): void {
    [$match] = gameOpsConsumersMatch();
    $newer = '01JSESSIONB000000000000000';

    event(new MatchSessionFailed($newer, $match->id, $match->brand_id, 'server_lost', '2026-11-21T18:30:00+00:00'));
    // The first session's abandon arrives late: it is not the badge's session.
    event(new MatchSessionClosed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'abandoned', '2026-11-21T18:40:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBe('server_lost');

    // Another session at exactly the row's instant does not override it; a
    // strictly newer one does.
    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'configure_failed', '2026-11-21T18:30:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBe('server_lost');

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'configure_failed', '2026-11-21T18:31:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBe('configure_failed');
});

it('creates no row for a close or a finish of a match GameOps never reported on (#423)', function (): void {
    [$match] = gameOpsConsumersMatch();

    event(new MatchSessionClosed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'cancelled', '2026-11-21T18:10:00+00:00'));
    event(new MatchFinished($match->id, $match->competition_id, $match->brand_id, null, [], '2026-11-21T18:20:00+00:00'));

    expect(MatchServer::withoutBrandScope()->count())->toBe(0);
});

it('ignores a failure or an unhealthy flag that arrives after the match finished or was cancelled (#423)', function (MatchState $state): void {
    [$match] = gameOpsConsumersMatch();
    $match->forceFill(['state' => $state])->save();

    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'server_lost', '2026-11-21T18:30:00+00:00'));
    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:20:00+00:00', '2026-11-21T18:31:00+00:00'));

    expect(MatchServer::withoutBrandScope()->where('match_id', $match->id)->value('session_state'))->toBeNull()
        ->and(gameOpsConsumersHistory($match))->not->toContain('session_failed');
})->with([
    'finished' => [MatchState::Finished],
    'cancelled' => [MatchState::Cancelled],
]);

it('remembers which session flagged the match unhealthy (#423)', function (): void {
    [$match] = gameOpsConsumersMatch();

    event(new SessionUnhealthy('01JSESSION0000000000000000', $match->id, $match->brand_id, '2026-11-21T18:20:00+00:00', '2026-11-21T18:31:00+00:00'));

    $server = MatchServer::withoutBrandScope()->where('match_id', $match->id)->sole();

    expect($server->session_state)->toBe('unhealthy')
        ->and($server->match_session_id)->toBe('01JSESSION0000000000000000');
});

/**
 * The match's competition runs on a GameOps game of `$engine`: the discipline
 * is a video game with that game and a mode, as `ScheduleMatch` announces it.
 */
function gameOpsConsumersOnServers(CompetitionMatch $match, string $engine = 'cs2'): void
{
    $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();
    $gameId = pickerTestAnnounce($match->brand_id, engine: $engine);

    Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->firstOrFail()
        ->forceFill(['kind' => 'video_game', 'game_id' => $gameId, 'game_mode' => 'competitive', 'map_pool' => ['de_mirage', 'de_nuke', 'de_inferno']])
        ->save();
    $match->forceFill(['announced_at' => now()->subHour()])->save();
}

function gameOpsConsumersDesk(CompetitionMatch $match): ?DeskMatchData
{
    $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();

    return collect(app(TournamentDesk::class)->for($competition->fresh())->matches)->firstWhere('id', $match->id);
}

it('says "No server yet" and links to the session for a match past its time that GameOps reported nothing on (C4)', function (): void {
    [$match] = gameOpsConsumersMatch();
    $this->activateModule('game-ops', Brand::query()->findOrFail($match->brand_id));
    gameOpsConsumersOnServers($match);
    $link = route('admin.game-ops.sessions.index', ['match' => $match->id], absolute: false);

    // Before its time, and inside the five minutes of grace: nothing.
    $before = gameOpsConsumersDesk($match);
    $match->forceFill(['scheduled_at' => now()->subMinutes(4)])->save();
    $grace = gameOpsConsumersDesk($match);
    $match->forceFill(['scheduled_at' => now()->subMinutes(6)])->save();
    $late = gameOpsConsumersDesk($match);

    expect($before?->sessionState)->toBeNull()
        ->and($grace?->sessionState)->toBeNull()
        ->and($late?->sessionState)->toBe(TournamentDesk::NO_SERVER)
        ->and($late?->sessionUrl)->toBe($link);

    // A failure takes over the badge and keeps the link; going live clears both.
    event(new MatchSessionFailed('01JSESSION0000000000000000', $match->id, $match->brand_id, 'provisioning_failed', now()->toIso8601String()));
    $failed = gameOpsConsumersDesk($match);
    event(gameOpsConsumersLive($match, now()->toIso8601String()));
    $live = gameOpsConsumersDesk($match);

    expect($failed?->sessionState)->toBe('provisioning_failed')
        ->and($failed?->sessionUrl)->toBe($link)
        ->and($live?->sessionState)->toBe('live')
        ->and($live?->sessionUrl)->toBeNull();
});

it('says nothing about servers where GameOps runs none: module off, a hand-played game, or a match never announced (C4)', function (string $case): void {
    [$match] = gameOpsConsumersMatch();

    if ($case !== 'module off') {
        $this->activateModule('game-ops', Brand::query()->findOrFail($match->brand_id));
    }

    gameOpsConsumersOnServers($match, $case === 'manual engine' ? 'manual' : 'cs2');
    $match->forceFill(['scheduled_at' => now()->subMinutes(30), 'announced_at' => $case === 'not announced' ? null : $match->announced_at])->save();

    expect(gameOpsConsumersDesk($match)?->sessionState)->toBeNull()
        ->and(gameOpsConsumersDesk($match)?->sessionUrl)->toBeNull();
})->with(['module off', 'manual engine', 'not announced']);

it('links every match a server runs to its GameOps session, and opens the stage of the match the address names (#818)', function (): void {
    [$match] = gameOpsConsumersMatch();
    $this->activateModule('game-ops', Brand::query()->findOrFail($match->brand_id));
    $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();

    // No game server for the discipline yet: no link.
    expect(gameOpsConsumersDesk($match)?->gameOpsUrl)->toBeNull();

    gameOpsConsumersOnServers($match);

    expect(gameOpsConsumersDesk($match)?->gameOpsUrl)
        ->toBe(route('admin.game-ops.sessions.index', ['match' => $match->id], absolute: false));

    $desk = app(TournamentDesk::class);

    expect($desk->for($competition->fresh(), null, null, $match->id)->stage?->id)->toBe($match->stage_id)
        // An id of no match of this competition falls back to the first stage.
        ->and($desk->for($competition->fresh(), null, null, (string) Str::ulid())->stage?->id)->toBe($match->stage_id);
});

it('gives each side of a desk match its roster with the names the check-in desk shows, for "Show seats" (#819)', function (): void {
    [$match] = gameOpsConsumersMatch();
    $side = gameOpsConsumersDesk($match)?->sides[0];

    expect($side?->members)->not->toBe([])
        ->and($side?->members[0]->userId)->toBeString()
        ->and($side?->members[0]->displayName)->not->toBe('');
});

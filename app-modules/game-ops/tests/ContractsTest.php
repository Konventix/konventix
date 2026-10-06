<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Matches\MatchSpec;
use Konventix\GameOps\Matches\Testing\FakeMatchHandler;
use Konventix\GameOps\Matches\WebhookTarget;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\LeaseKeys;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Servers\LeaseRequest;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
});

it('builds the lease body deterministically, labels sorted, so a retry is byte-for-byte the same', function (): void {
    $a = new LeaseRequest('konventix-x-1', 'cs2-competitive', 7200, ['konventix.session-id' => 'S', 'konventix.brand-id' => 'B', 'konventix.match-id' => 'M']);
    $b = new LeaseRequest('konventix-x-1', 'cs2-competitive', 7200, ['konventix.match-id' => 'M', 'konventix.brand-id' => 'B', 'konventix.session-id' => 'S']);

    expect(json_encode($a->body()))->toBe(json_encode($b->body()))
        ->and($a->body())->toBe([
            'template' => 'cs2-competitive',
            'ttlSeconds' => 7200,
            'labels' => ['konventix.brand-id' => 'B', 'konventix.match-id' => 'M', 'konventix.session-id' => 'S'],
        ]);
});

it('knows which lease phases are terminal', function (): void {
    expect(LeasePhase::Released->isTerminal())->toBeTrue()
        ->and(LeasePhase::Expired->isTerminal())->toBeTrue()
        ->and(LeasePhase::Failed->isTerminal())->toBeTrue()
        ->and(LeasePhase::Pending->isTerminal())->toBeFalse()
        ->and(LeasePhase::Allocating->isTerminal())->toBeFalse()
        ->and(LeasePhase::Ready->isTerminal())->toBeFalse();
});

it('never shows or serializes server credentials, and maps an empty server password to null', function (): void {
    $credentials = new ServerCredentials('rcon-very-secret', '');

    expect($credentials->rconPassword())->toBe('rcon-very-secret')
        ->and($credentials->serverPassword())->toBeNull()
        ->and(print_r($credentials, true))->not->toContain('rcon-very-secret')
        ->and(print_r($credentials, true))->not->toContain('rcon-very-secret')
        ->and(json_encode($credentials))->toBe('{}')
        ->and(fn () => serialize($credentials))->toThrow(LogicException::class);

    expect((new ServerCredentials('r', 'join-me'))->serverPassword())->toBe('join-me');
});

it('round-trips a handler report through an array, the only shape a job may carry', function (HandlerReportKind $kind): void {
    $report = new HandlerReport(
        kind: $kind,
        scores: ['01ENTRANTA' => 2, '01ENTRANTB' => 1],
        winnerEntrantId: '01ENTRANTA',
        maps: [['name' => 'de_mirage', 'scores' => ['01ENTRANTA' => 13, '01ENTRANTB' => 7]]],
        occurredAt: CarbonImmutable::parse('2026-10-05T18:00:00.123456Z'),
    );

    $back = HandlerReport::ofArray($report->toArray());

    expect($back->kind)->toBe($kind)
        ->and($back->scores)->toBe(['01ENTRANTA' => 2, '01ENTRANTB' => 1])
        ->and($back->winnerEntrantId)->toBe('01ENTRANTA')
        ->and($back->maps)->toBe($report->maps)
        ->and($back->occurredAt->equalTo($report->occurredAt))->toBeTrue()
        ->and($back->occurredAt->format('u'))->toBe('123456')
        ->and($back->toArray())->toBe($report->toArray());
})->with(HandlerReportKind::cases());

it('round-trips a report with no winner, no scores and no maps', function (HandlerReportKind $kind): void {
    $report = new HandlerReport($kind, [], null, [], CarbonImmutable::parse('2026-10-05T18:00:00Z'));

    $back = HandlerReport::ofArray($report->toArray());

    expect($back->kind)->toBe($kind)
        ->and($back->scores)->toBe([])
        ->and($back->winnerEntrantId)->toBeNull()
        ->and($back->maps)->toBe([])
        ->and($back->toArray())->toBe($report->toArray());
})->with(HandlerReportKind::cases());

it('derives keys and lease ids the way Spawnpoint does, in one place', function (): void {
    expect(LeaseKeys::idempotencyKeyFor('01K6TESTSESSION0000000000A', 2))->toBe('konventix-01K6TESTSESSION0000000000A-2')
        ->and(LeaseKeys::leaseIdFor('konventix-match-4711'))->toBe('lease-d74377905d39a64b')
        ->and(FakeServerProvider::leaseIdFor('konventix-match-4711'))->toBe(LeaseKeys::leaseIdFor('konventix-match-4711'));
});

it('records what the fake provider was asked and replays an acquire for the same key', function (): void {
    $fake = gameOpsFakeProvider();
    $connection = GameOpsConnection::factory()->create(['kind' => ConnectionKind::Spawnpoint]);
    $request = new LeaseRequest('konventix-s-1', 'cs2-competitive', 7200, ['konventix.session-id' => 's']);

    $first = $fake->acquire($connection, $request);
    $second = $fake->acquire($connection, $request);

    expect($first->id)->toBe($second->id)
        ->and($first->phase)->toBe(LeasePhase::Pending)
        ->and($fake->acquired)->toHaveCount(2)
        ->and($fake->leasesLabelled($connection, 'konventix.session-id', 's'))->toHaveCount(1);

    $fake->failNext(new ProviderMisconfigured('nope'));
    expect(fn () => $fake->status($connection, $first->id))->toThrow(ProviderMisconfigured::class);
    expect($fake->status($connection, $first->id)?->id)->toBe($first->id);
});

it('answers the installed fakes through the resolvers and refuses an engine or kind with no driver', function (): void {
    $connection = GameOpsConnection::factory()->create(['kind' => ConnectionKind::Spawnpoint]);
    $provider = gameOpsFakeProvider();
    $handler = gameOpsFakeHandler();

    expect(app(ServerProviderResolver::class)->for($connection))->toBe($provider)
        ->and(app(MatchHandlerResolver::class)->for(GameEngine::Cs2))->toBe($handler);

    $bare = new ServerProviderResolver(app());
    expect(fn () => $bare->for($connection))->toThrow(ProviderMisconfigured::class);

    $bareHandlers = new MatchHandlerResolver(app());
    expect(fn () => $bareHandlers->for(GameEngine::Cs2))->toThrow(HandlerRejected::class);
});

it('lets a test run code in the middle of a fake configure, to stage a desk action in flight', function (): void {
    $handler = new FakeMatchHandler;
    $ran = false;
    $handler->onConfigure(function () use (&$ran): void {
        $ran = true;
    });

    $connection = GameOpsConnection::factory()->create(['kind' => ConnectionKind::Tmt2]);
    $id = $handler->configure(
        $connection,
        new MatchSpec('S', [], 1, ['de_mirage']),
        new ServerEndpoint('10.0.0.1', 27015, 27020),
        new ServerCredentials('r', ''),
        new WebhookTarget('http://x', []),
    );

    expect($ran)->toBeTrue()
        ->and($id)->toBe('tmt-1')
        ->and($handler->configured[0]['rconPassword'])->toBe('r');
});

it('derives the idempotency key of a session attempt and resolves its handler through the game engine', function (): void {
    $session = MatchSession::factory()->create();
    $handler = gameOpsFakeHandler();

    expect(LeaseKeys::idempotencyKey($session, 3))->toBe('konventix-'.$session->id.'-3')
        ->and(app(MatchHandlerResolver::class)->forSession($session))->toBe($handler);

    $bare = new MatchHandlerResolver(app(), ['cs2' => FakeMatchHandler::class]);
    expect($bare->forSession($session))->toBeInstanceOf(FakeMatchHandler::class);

    $unknown = new MatchHandlerResolver(app());
    expect(fn () => $unknown->forSession($session))->toThrow(HandlerRejected::class);
});

it('records a configure attempt even when the scripted failure throws', function (): void {
    $handler = new FakeMatchHandler;
    $handler->failNext(new HandlerUnavailable('down'));
    $connection = GameOpsConnection::factory()->create(['kind' => ConnectionKind::Tmt2]);
    $spec = new MatchSpec('S', [], 1, ['de_mirage']);
    $server = new ServerEndpoint('10.0.0.1', 27015, null);
    $webhook = new WebhookTarget('http://x', []);

    expect(fn () => $handler->configure($connection, $spec, $server, new ServerCredentials('r', ''), $webhook))
        ->toThrow(HandlerUnavailable::class)
        ->and($handler->configured)->toHaveCount(1);

    expect($handler->configure($connection, $spec, $server, new ServerCredentials('r', ''), $webhook))->toBe('tmt-2');
});

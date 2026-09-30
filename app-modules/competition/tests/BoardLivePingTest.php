<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Competition\Board\BoardPingCoalescer;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Board\Events\CompetitionBoardChanged;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Realtime\OperatorReverbApp;

/**
 * The board's live ping (#374, D-RVB-05): every board trigger records its
 * event in the request-scoped coalescer after commit, and the request's (or
 * job's) end queues one `CompetitionBoardChanged` per event — not one per
 * trigger (a planned round used to send 32), and never inline.
 */
function boardLivePingFlush(): void
{
    app(DeferredCallbackCollection::class)->invoke();
}

/**
 * @return Collection<int, string> the event ids of the queued board pings
 */
function boardLivePingQueued(): Collection
{
    return Queue::pushed(BroadcastEvent::class, fn (BroadcastEvent $job): bool => $job->event instanceof CompetitionBoardChanged)
        ->map(fn (BroadcastEvent $job): string => $job->event->eventId)
        ->values();
}

it('is queued, never sent inline', function (): void {
    expect(new CompetitionBoardChanged('01EVENT', 1))
        ->toBeInstanceOf(ShouldBroadcast::class)
        ->not->toBeInstanceOf(ShouldBroadcastNow::class);
});

it('goes out on the operator connection when Reverb is the broadcaster, on the default otherwise', function (): void {
    config(['broadcasting.default' => 'null']);
    expect(new CompetitionBoardChanged('01EVENT', 1)->broadcastConnections())->toBe([null]);

    config(['broadcasting.default' => 'reverb']);
    expect(new CompetitionBoardChanged('01EVENT', 1)->broadcastConnections())->toBe([OperatorReverbApp::CONNECTION]);
});

it('sends no ping when Reverb is the broadcaster but there is no operator connection', function (): void {
    config(['broadcasting.default' => 'reverb']);
    config(['broadcasting.connections' => Arr::except(config('broadcasting.connections'), [OperatorReverbApp::CONNECTION])]);

    // Never the ambient brand app's default connection.
    expect(new CompetitionBoardChanged('01EVENT', 1)->broadcastConnections())->toBe([]);
});

it('keeps the ping when an Artisan::call runs during the request', function (): void {
    $this->withBrand();
    Queue::fake();
    $competition = Competition::factory()->create();

    event(new BoardInputChanged($competition->brand_id, $competition->event_id));

    // CommandFinished flushes the deferred collection (even in HTTP), and a
    // trigger after it must still get its ping.
    Artisan::call('list');
    event(new BoardInputChanged($competition->brand_id, $competition->event_id));
    boardLivePingFlush();

    expect(boardLivePingQueued()->unique()->all())->toBe([$competition->event_id])
        ->and(app(BoardPingCoalescer::class)->pending())->toBe([]);
});

it('sends the ping of a failed job attempt too', function (): void {
    $this->withBrand();
    Queue::fake();
    $competition = Competition::factory()->create();
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('hasFailed')->andReturn(true);

    event(new BoardInputChanged($competition->brand_id, $competition->event_id));
    event(new JobAttempted('redis', $job, new RuntimeException('the job blew up')));

    // What was recorded has committed, so the failure must not swallow it (always: true).
    expect(boardLivePingQueued()->all())->toBe([$competition->event_id]);
});

it('takes the version at flush time, not at trigger time', function (): void {
    $this->withBrand();
    Queue::fake();
    $competition = Competition::factory()->create();

    $this->travelTo(now()->startOfSecond());
    event(new BoardInputChanged($competition->brand_id, $competition->event_id));

    $this->travelTo(now()->addSeconds(5));
    $flushedAt = (int) now()->getTimestampMs();
    boardLivePingFlush();

    // Same unit as BoardProjection's version (ms), read after commit so it is never older than the data a refetch sees.
    $versions = Queue::pushed(BroadcastEvent::class)->map(fn (BroadcastEvent $job): int => $job->event->version)->all();
    expect($versions)->toBe([$flushedAt]);
});

it('coalesces every trigger of one request into one ping per event, sent when the request ends', function (): void {
    $this->withBrand();
    Queue::fake();
    $first = Competition::factory()->forEvent((string) Str::ulid())->create();
    $second = Competition::factory()->forEvent((string) Str::ulid())->create();

    foreach (range(1, 5) as $ignored) {
        event(new BoardInputChanged($first->brand_id, $first->event_id));
    }
    event(new BoardInputChanged($second->brand_id, $second->event_id));

    // Nothing is queued while the request is still running.
    expect(boardLivePingQueued())->toHaveCount(0)
        ->and(app(BoardPingCoalescer::class)->pending())->toEqualCanonicalizing([$first->event_id, $second->event_id]);

    boardLivePingFlush();

    // Five triggers for the first event and one for the second: one ping each.
    expect(boardLivePingQueued()->all())->toEqualCanonicalizing([$first->event_id, $second->event_id])
        ->and(app(BoardPingCoalescer::class)->pending())->toBe([]);
});

it('sends nothing for a trigger whose transaction rolls back', function (): void {
    $this->withBrand();
    Queue::fake();
    $competition = Competition::factory()->create();

    try {
        DB::transaction(function () use ($competition): void {
            event(new BoardInputChanged($competition->brand_id, $competition->event_id));

            throw new RuntimeException('a later guard refused the write');
        });
    } catch (RuntimeException) {
        // The write never happened.
    }

    boardLivePingFlush();

    expect(boardLivePingQueued())->toHaveCount(0)
        ->and(app(BoardPingCoalescer::class)->pending())->toBe([]);
});

it('does not carry one request\'s pending ping into the next', function (): void {
    $this->withBrand();
    Queue::fake();
    $competition = Competition::factory()->create();

    // Request one records the event and ends without reaching its flush.
    event(new BoardInputChanged($competition->brand_id, $competition->event_id));

    // The request boundary Octane gives: scoped instances are forgotten,
    // the coalescer's pending set and the deferred callbacks with them.
    app()->forgetScopedInstances();

    event(new BoardInputChanged($competition->brand_id, $competition->event_id));
    boardLivePingFlush();

    // A singleton coalescer would still hold request one's entry and skip this ping.
    expect(boardLivePingQueued()->all())->toBe([$competition->event_id]);
});

it('sends a queue job\'s ping when the job attempt ends', function (): void {
    $this->withBrand();
    Queue::fake();
    $competition = Competition::factory()->create();
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('hasFailed')->andReturn(false);

    event(new BoardInputChanged($competition->brand_id, $competition->event_id));
    event(new BoardInputChanged($competition->brand_id, $competition->event_id));

    // What the worker fires after every attempt on a real (non-sync) connection.
    event(new JobAttempted('redis', $job));

    expect(boardLivePingQueued()->all())->toBe([$competition->event_id]);
});

it('sends one ping after a console board write, once the response is out', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    competitionConsoleEvent($brand, 'SXLan 27', $eventId);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);
    Queue::fake();

    $this->actingAs($desk)
        ->post('http://admin.tournaments.test/admin/competition-pauses', [
            'event' => $eventId,
            'label' => 'Quiz',
            'startsAt' => '2026-11-20T19:00:00+00:00',
            'endsAt' => '2026-11-20T20:00:00+00:00',
            'kind' => 'stop',
        ])
        ->assertSessionHasNoErrors();

    // The test kernel terminates the request like Octane does, which runs the deferred flush.
    expect(boardLivePingQueued()->all())->toBe([$eventId]);
});

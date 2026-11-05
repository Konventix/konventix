<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Event\Actions\AnnounceEvent;
use Konventix\Event\Actions\ArchiveEvent;
use Konventix\Event\Actions\CancelEvent;
use Konventix\Event\Actions\ConcludeEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Actions\UndoStartEvent;
use Konventix\Event\Actions\UnpublishEvent;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Event\Support\EventStateAnnouncer;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;

/**
 * Exercises each lifecycle Action (SPEC.md "Event lifecycle") for both legal
 * and illegal starting states, and that each emits its contract event
 * (SPEC.md "Public contract") with exactly the documented payload.
 */
beforeEach(function (): void {
    $this->withBrand();
});

it('publishes a draft event and emits EventPublished', function (): void {
    EventFacade::fake([
        EventPublished::class,
        EventUnpublished::class,
        EventRescheduled::class,
        EventCancelled::class,
        EventConcluded::class,
        EventArchived::class,
    ]);

    $event = Event::factory()->create();

    $published = (new PublishEvent)->handle($event);

    expect($published->state)->toBe(EventLifecycleState::Published)
        ->and($published->published_at)->not->toBeNull();

    EventFacade::assertDispatched(
        EventPublished::class,
        fn (EventPublished $e): bool => $e->eventId === $event->id
            && $e->brandId === $event->brand_id
            && $e->publishedAt === $published->published_at->toIso8601String(),
    );
});

it('publishes an announced event', function (): void {
    $event = Event::factory()->announced()->create();

    $published = (new PublishEvent)->handle($event);

    expect($published->state)->toBe(EventLifecycleState::Published);
});

it('refuses to publish an event that is already published', function (): void {
    $event = Event::factory()->published()->create();

    (new PublishEvent)->handle($event);
})->throws(IllegalEventStateTransitionException::class);

it('unpublishes a published event back to announced and emits EventUnpublished', function (): void {
    EventFacade::fake([
        EventPublished::class,
        EventUnpublished::class,
        EventRescheduled::class,
        EventCancelled::class,
        EventConcluded::class,
        EventArchived::class,
    ]);

    $event = Event::factory()->published()->create();

    $unpublished = (new UnpublishEvent)->handle($event);

    expect($unpublished->state)->toBe(EventLifecycleState::Announced)
        ->and($unpublished->published_at)->toBeNull();

    EventFacade::assertDispatched(
        EventUnpublished::class,
        fn (EventUnpublished $e): bool => $e->eventId === $event->id && $e->brandId === $event->brand_id,
    );
});

it('refuses to unpublish a draft event', function (): void {
    $event = Event::factory()->create();

    (new UnpublishEvent)->handle($event);
})->throws(IllegalEventStateTransitionException::class);

it('cancels a published event with a reason and emits EventCancelled', function (): void {
    EventFacade::fake([
        EventPublished::class,
        EventUnpublished::class,
        EventRescheduled::class,
        EventCancelled::class,
        EventConcluded::class,
        EventArchived::class,
    ]);

    $event = Event::factory()->published()->create();

    $cancelled = (new CancelEvent)->handle($event, 'venue-unavailable');

    expect($cancelled->state)->toBe(EventLifecycleState::Cancelled)
        ->and($cancelled->reason_code)->toBe('venue-unavailable')
        ->and($cancelled->cancelled_at)->not->toBeNull();

    EventFacade::assertDispatched(
        EventCancelled::class,
        fn (EventCancelled $e): bool => $e->eventId === $event->id
            && $e->brandId === $event->brand_id
            && $e->reasonCode === 'venue-unavailable'
            && $e->cancelledAt === $cancelled->cancelled_at->toIso8601String(),
    );
});

it('cancels a running event', function (): void {
    $event = Event::factory()->running()->create();

    $cancelled = (new CancelEvent)->handle($event, 'force-majeure');

    expect($cancelled->state)->toBe(EventLifecycleState::Cancelled);
});

it('refuses to cancel an archived event', function (): void {
    $event = Event::factory()->archived()->create();

    (new CancelEvent)->handle($event, 'too-late');
})->throws(IllegalEventStateTransitionException::class);

it('concludes a running event and emits EventConcluded', function (): void {
    EventFacade::fake([
        EventPublished::class,
        EventUnpublished::class,
        EventRescheduled::class,
        EventCancelled::class,
        EventConcluded::class,
        EventArchived::class,
    ]);

    $event = Event::factory()->running()->create();

    $concluded = (new ConcludeEvent)->handle($event);

    expect($concluded->state)->toBe(EventLifecycleState::Concluded)
        ->and($concluded->concluded_at)->not->toBeNull();

    EventFacade::assertDispatched(
        EventConcluded::class,
        fn (EventConcluded $e): bool => $e->eventId === $event->id
            && $e->brandId === $event->brand_id
            && $e->concludedAt === $concluded->concluded_at->toIso8601String(),
    );
});

/**
 * "Now" for the D-EVT-17 tests: fixed, so "over" and "not over yet" never
 * depend on the day the suite runs. Each test travels here itself.
 */
function eventLifecycleNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-10-24 12:00:00', 'UTC');
}

/**
 * An event that ended on 2026-10-20 (Berlin wall clock), i.e. before
 * `eventLifecycleNow()`; `$attributes` override that.
 *
 * @param  array<string, mixed>  $attributes
 */
function eventLifecycleEnded(string $state, array $attributes = []): Event
{
    return Event::factory()->{$state}()->create([
        'starts_at' => '2026-10-19 10:00:00',
        'ends_at' => '2026-10-20 18:00:00',
        'timezone' => 'Europe/Berlin',
        ...$attributes,
    ]);
}

it('concludes a published event whose end has passed in one step, without starting it', function (): void {
    $this->travelTo(eventLifecycleNow());
    EventFacade::fake([
        EventStarted::class,
        EventConcluded::class,
    ]);

    $event = eventLifecycleEnded('published');

    $concluded = (new ConcludeEvent)->handle($event);

    expect($concluded->state)->toBe(EventLifecycleState::Concluded)
        ->and($concluded->concluded_at)->not->toBeNull();

    EventFacade::assertDispatchedTimes(EventConcluded::class, 1);
    EventFacade::assertDispatched(
        EventConcluded::class,
        fn (EventConcluded $e): bool => $e->eventId === $event->id
            && $e->brandId === $event->brand_id
            && $e->concludedAt === $concluded->concluded_at->toIso8601String(),
    );
    EventFacade::assertNotDispatched(EventStarted::class);
});

it('concludes an announced event whose end has passed', function (): void {
    $this->travelTo(eventLifecycleNow());
    EventFacade::fake([EventConcluded::class]);

    $concluded = (new ConcludeEvent)->handle(eventLifecycleEnded('announced'));

    expect($concluded->state)->toBe(EventLifecycleState::Concluded)
        ->and($concluded->concluded_at)->not->toBeNull();

    EventFacade::assertDispatchedTimes(EventConcluded::class, 1);
});

it('refuses to conclude a published or announced event before its end', function (string $state): void {
    $this->travelTo(eventLifecycleNow());
    EventFacade::fake([EventConcluded::class]);

    $event = eventLifecycleEnded($state, [
        'starts_at' => '2026-10-24 10:00:00',
        'ends_at' => '2026-10-24 18:00:00',
    ]);

    expect(fn () => (new ConcludeEvent)->handle($event))
        ->toThrow(IllegalEventStateTransitionException::class, 'before its end');

    expect($event->refresh()->state)->toBe(EventLifecycleState::from($state))
        ->and($event->concluded_at)->toBeNull();

    EventFacade::assertNotDispatched(EventConcluded::class);
})->with(['published', 'announced']);

it('reads the end as a wall clock in the event\'s own zone', function (): void {
    // Now is 2026-10-24 12:00 UTC. A wall-clock end of 20:00 that day is
    // 18:00 UTC in Berlin (still ahead) but 07:00 UTC in Auckland (behind).
    $this->travelTo(eventLifecycleNow());
    $berlin = eventLifecycleEnded('published', [
        'starts_at' => '2026-10-24 10:00:00',
        'ends_at' => '2026-10-24 20:00:00',
        'timezone' => 'Europe/Berlin',
    ]);
    $auckland = eventLifecycleEnded('published', [
        'starts_at' => '2026-10-24 10:00:00',
        'ends_at' => '2026-10-24 20:00:00',
        'timezone' => 'Pacific/Auckland',
    ]);

    expect(fn () => (new ConcludeEvent)->handle($berlin))->toThrow(IllegalEventStateTransitionException::class)
        ->and((new ConcludeEvent)->handle($auckland)->state)->toBe(EventLifecycleState::Concluded);
});

it('treats the very moment of the end as over', function (): void {
    $this->travelTo(eventLifecycleNow());
    // 14:00 in Berlin (CEST, UTC+2) is 12:00 UTC: exactly "now".
    $event = eventLifecycleEnded('published', [
        'starts_at' => '2026-10-24 10:00:00',
        'ends_at' => '2026-10-24 14:00:00',
        'timezone' => 'Europe/Berlin',
    ]);

    expect($event->hasEnded())->toBeTrue()
        ->and((new ConcludeEvent)->handle($event)->state)->toBe(EventLifecycleState::Concluded);
});

it('refuses to conclude a concluded, archived or cancelled event even after its end', function (string $state): void {
    $this->travelTo(eventLifecycleNow());
    EventFacade::fake([EventConcluded::class]);

    $event = eventLifecycleEnded($state);

    expect(fn () => (new ConcludeEvent)->handle($event))
        ->toThrow(IllegalEventStateTransitionException::class);

    EventFacade::assertNotDispatched(EventConcluded::class);
})->with(['concluded', 'archived', 'cancelled']);

it('refuses to conclude a draft event even after its end', function (): void {
    $this->travelTo(eventLifecycleNow());
    $draft = Event::factory()->create([
        'starts_at' => '2026-10-19 10:00:00',
        'ends_at' => '2026-10-20 18:00:00',
        'timezone' => 'Europe/Berlin',
    ]);

    (new ConcludeEvent)->handle($draft);
})->throws(IllegalEventStateTransitionException::class);

it('archives a concluded event and emits EventArchived', function (): void {
    EventFacade::fake([
        EventPublished::class,
        EventUnpublished::class,
        EventRescheduled::class,
        EventCancelled::class,
        EventConcluded::class,
        EventArchived::class,
    ]);

    $event = Event::factory()->concluded()->create();

    $archived = (new ArchiveEvent)->handle($event);

    expect($archived->state)->toBe(EventLifecycleState::Archived)
        ->and($archived->archived_at)->not->toBeNull();

    EventFacade::assertDispatched(
        EventArchived::class,
        fn (EventArchived $e): bool => $e->eventId === $event->id
            && $e->brandId === $event->brand_id
            && $e->archivedAt === $archived->archived_at->toIso8601String(),
    );
});

it('archives a cancelled event', function (): void {
    $event = Event::factory()->cancelled()->create();

    $archived = (new ArchiveEvent)->handle($event);

    expect($archived->state)->toBe(EventLifecycleState::Archived);
});

it('refuses to archive a draft event', function (): void {
    $event = Event::factory()->create();

    (new ArchiveEvent)->handle($event);
})->throws(IllegalEventStateTransitionException::class);

/*
|--------------------------------------------------------------------------
| Undo start (#672)
|--------------------------------------------------------------------------
*/

it('takes a running event back to published with its own contract event, not a second EventPublished', function (): void {
    EventFacade::fake([EventPublished::class, EventStartUndone::class]);

    $event = Event::factory()->running()->create();

    $undone = (new UndoStartEvent)->handle($event);

    expect($undone->state)->toBe(EventLifecycleState::Published);

    EventFacade::assertDispatched(
        EventStartUndone::class,
        fn (EventStartUndone $e): bool => $e->eventId === $event->id && $e->brandId === $event->brand_id,
    );
    // EventPublished has listeners of its own (Registration's and Resources'
    // "first went public" stamps and their cache bumps); none may run again.
    EventFacade::assertNotDispatched(EventPublished::class);
});

it('refuses to undo a start from any state but running', function (EventLifecycleState $state): void {
    $event = Event::factory()->create(['state' => $state]);

    expect(fn () => (new UndoStartEvent)->handle($event))->toThrow(IllegalEventStateTransitionException::class)
        ->and($event->refresh()->state)->toBe($state);
})->with([
    EventLifecycleState::Draft,
    EventLifecycleState::Announced,
    EventLifecycleState::Published,
    EventLifecycleState::Concluded,
    EventLifecycleState::Cancelled,
    EventLifecycleState::Archived,
]);

it('writes the undo to the audit log with the acting user', function (): void {
    $event = Event::factory()->running()->create();
    $user = (string) Str::ulid();

    app(ActorContext::class)->runAs(
        Actor::fromPrincipal(new GenericUser(['id' => $user])),
        fn () => (new UndoStartEvent)->handle($event),
    );

    $entry = AuditLogEntry::query()->where('action', 'event.start-undone')->sole();

    expect($entry->subject_id)->toBe($event->id)
        ->and($entry->brand_id)->toBe($event->brand_id)
        ->and($entry->actor_user_id)->toBe($user);
});

it('writes every state change to the audit log with the acting person', function (EventLifecycleState $from, string $action, Closure $change): void {
    $event = Event::factory()->create(['state' => $from]);
    $user = (string) Str::ulid();

    app(ActorContext::class)->runAs(
        Actor::fromPrincipal(new GenericUser(['id' => $user])),
        fn () => $change($event),
    );

    $entry = AuditLogEntry::query()->where('action', $action)->sole();

    expect($entry->subject_id)->toBe($event->id)
        ->and($entry->brand_id)->toBe($event->brand_id)
        ->and($entry->actor_user_id)->toBe($user);
})->with([
    'announce' => [EventLifecycleState::Draft, 'event.announced', fn (Event $event) => (new AnnounceEvent)->handle($event)],
    'publish' => [EventLifecycleState::Announced, 'event.published', fn (Event $event) => (new PublishEvent)->handle($event)],
    'unpublish' => [EventLifecycleState::Published, 'event.unpublished', fn (Event $event) => (new UnpublishEvent)->handle($event)],
    'start' => [EventLifecycleState::Published, 'event.started', fn (Event $event) => (new StartEvent)->handle($event)],
    'conclude' => [EventLifecycleState::Running, 'event.concluded', fn (Event $event) => (new ConcludeEvent)->handle($event)],
    'cancel' => [EventLifecycleState::Published, 'event.cancelled', fn (Event $event) => (new CancelEvent)->handle($event, 'weather')],
    'archive' => [EventLifecycleState::Concluded, 'event.archived', fn (Event $event) => (new ArchiveEvent)->handle($event)],
]);

it('leaves no audit entry for a refused state change', function (): void {
    $event = Event::factory()->create(['state' => EventLifecycleState::Draft]);

    expect(fn () => (new StartEvent)->handle($event))->toThrow(IllegalEventStateTransitionException::class)
        ->and(AuditLogEntry::query()->where('subject_id', $event->id)->count())->toBe(0);
});

it('leaves no audit entry when read models are rebuilt from the current state', function (): void {
    $event = Event::factory()->running()->create();

    EventStateAnnouncer::announce($event, withState: true);

    expect(AuditLogEntry::query()->where('subject_id', $event->id)->where('action', 'like', 'event.%')->count())->toBe(0);
});

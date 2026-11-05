<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Actions\AnnounceEvent;
use Konventix\Event\Actions\ArchiveEvent;
use Konventix\Event\Actions\AssignVenue;
use Konventix\Event\Actions\CancelEvent;
use Konventix\Event\Actions\ConcludeEvent;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\CreateVenue;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\SaveEventHubLayout;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Actions\SyncEventDays;
use Konventix\Event\Actions\UnassignVenue;
use Konventix\Event\Actions\UndoStartEvent;
use Konventix\Event\Actions\UnpublishEvent;
use Konventix\Event\Actions\UpdateEventDetails;
use Konventix\Event\Actions\UpdateVenue;
use Konventix\Event\Data\EventData;
use Konventix\Event\Data\HubLayoutEntryData;
use Konventix\Event\Data\UpdateHubLayoutData;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Enums\Permission as EventPermission;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventDay;
use Konventix\Event\Models\EventHubLayout;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 for Event's console Actions (addendum §3.1, R19, R20): one denial
 * per Action (audited, logged, nothing written), one allow per Action through
 * the dispatcher inside a resolved console scope, the console-brand row rule
 * on a sibling brand's row and on the brand-id Actions, the same-brand venue
 * check that moved into `AssignVenue`, the atomic event save, and the inner
 * `SyncEventDays`. The pages stay pinned by EventAdminTest and
 * EventConsoleRoutesTest.
 *
 * Helpers prefixed `eventAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function eventAuthData(string $slug = 'sxlan-2027', string $name = 'SXLan 2027'): EventData
{
    return new EventData(
        name: $name,
        slug: $slug,
        description: 'The LAN.',
        startsAt: '2027-05-14 18:00:00',
        endsAt: '2027-05-16 14:00:00',
        timezone: 'Europe/Berlin',
        visibility: EventVisibility::Public,
        reentryPolicy: ReentryPolicy::Unlimited,
        predecessorEventId: null,
    );
}

/** @return list<string> every Event capability plus console entry */
function eventAuthAllPermissions(): array
{
    return ['platform.access-admin', ...array_map(static fn (EventPermission $case): string => $case->value, EventPermission::cases())];
}

it('refuses each Event Action to a person without its capability, audited and logged, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $draft = Event::factory()->create();
    $published = Event::factory()->published()->create();
    $running = Event::factory()->running()->create();
    $concluded = Event::factory()->concluded()->create();
    $assigned = Event::factory()->create();
    $venue = Venue::factory()->create();
    $assigned->venues()->attach($venue->getKey(), ['is_primary' => false, 'brand_id' => $brand->getKey()]);
    $layout = new UpdateHubLayoutData(cards: [new HubLayoutEntryData(key: 'content.announcements', visible: false)], hubReplacesHome: false);

    foreach ([
        [AnnounceEvent::class, [$draft]],
        [PublishEvent::class, [$draft]],
        [UnpublishEvent::class, [$published]],
        [StartEvent::class, [$published]],
        [UndoStartEvent::class, [$running]],
        [ConcludeEvent::class, [$running]],
        [CancelEvent::class, [$published, 'venue-unavailable']],
        [ArchiveEvent::class, [$concluded]],
        [CreateEvent::class, [(string) $brand->getKey(), eventAuthData('denied')]],
        [UpdateEventDetails::class, [$draft, eventAuthData('renamed', 'Renamed'), []]],
        [SyncEventDays::class, [$draft, [['date' => '2027-05-14', 'label' => null]]]],
        [AssignVenue::class, [$draft, $venue, true]],
        [UnassignVenue::class, [$assigned, $venue]],
        [SaveEventHubLayout::class, [$draft, $layout]],
        [CreateVenue::class, [(string) $brand->getKey(), VenueData::from($venue)]],
    ] as [$action, $arguments]) {
        eventAssertDenied($action, ...$arguments);
    }

    expect($draft->refresh()->state)->toBe(EventLifecycleState::Draft)
        ->and($draft->name)->not->toBe('Renamed')
        ->and($published->refresh()->state)->toBe(EventLifecycleState::Published)
        ->and($running->refresh()->state)->toBe(EventLifecycleState::Running)
        ->and($concluded->refresh()->state)->toBe(EventLifecycleState::Concluded)
        ->and(Event::withoutBrandScope()->where('slug', 'denied')->exists())->toBeFalse()
        ->and(EventDay::withoutBrandScope()->where('event_id', $draft->id)->count())->toBe(0)
        ->and(DB::table('event_venues')->where('event_id', $draft->id)->count())->toBe(0)
        ->and(DB::table('event_venues')->where('event_id', $assigned->id)->count())->toBe(1)
        ->and(EventHubLayout::withoutBrandScope()->count())->toBe(0)
        ->and(Venue::withoutBrandScope()->count())->toBe(1);
});

it('runs each Event Action through the dispatcher for a holder of its capability in the console scope', function (): void {
    [$operator, $admin] = eventsAdminOperator(eventAuthAllPermissions());
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    eventConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);
    $brandId = (string) $brand->getKey();

    $event = $dispatcher->dispatch(CreateEvent::class, $brandId, eventAuthData('allowed'), [['date' => '2027-05-14', 'label' => null]]);
    expect($event->state)->toBe(EventLifecycleState::Draft)->and($event->days)->toHaveCount(1);

    $event = $dispatcher->dispatch(UpdateEventDetails::class, $event, eventAuthData('allowed', 'Renamed'), [['date' => '2027-05-15', 'label' => 'Main']]);
    expect($event->name)->toBe('Renamed')
        ->and(EventDay::withoutBrandScope()->where('event_id', $event->id)->pluck('label')->all())->toBe(['Main']);

    $venue = Venue::factory()->create();
    $dispatcher->dispatch(AssignVenue::class, $event, $venue, true);
    expect(DB::table('event_venues')->where('event_id', $event->id)->where('is_primary', true)->count())->toBe(1);
    $dispatcher->dispatch(UnassignVenue::class, $event, $venue);
    expect(DB::table('event_venues')->where('event_id', $event->id)->count())->toBe(0);

    $dispatcher->dispatch(SaveEventHubLayout::class, $event, new UpdateHubLayoutData(
        cards: [new HubLayoutEntryData(key: 'content.announcements', visible: false)],
        hubReplacesHome: true,
    ));
    expect(EventHubLayout::withoutBrandScope()->where('event_id', $event->id)->value('hub_replaces_home'))->toBeTrue();

    $event = $dispatcher->dispatch(AnnounceEvent::class, $event);
    expect($event->state)->toBe(EventLifecycleState::Announced);
    $event = $dispatcher->dispatch(PublishEvent::class, $event);
    expect($event->state)->toBe(EventLifecycleState::Published);
    $event = $dispatcher->dispatch(UnpublishEvent::class, $event);
    expect($event->state)->toBe(EventLifecycleState::Announced);
    $event = $dispatcher->dispatch(PublishEvent::class, $event);
    $event = $dispatcher->dispatch(StartEvent::class, $event);
    expect($event->state)->toBe(EventLifecycleState::Running);
    $event = $dispatcher->dispatch(UndoStartEvent::class, $event);
    expect($event->state)->toBe(EventLifecycleState::Published);
    $event = $dispatcher->dispatch(StartEvent::class, $event);
    $event = $dispatcher->dispatch(ConcludeEvent::class, $event);
    expect($event->state)->toBe(EventLifecycleState::Concluded);
    $event = $dispatcher->dispatch(ArchiveEvent::class, $event);
    expect($event->state)->toBe(EventLifecycleState::Archived);

    $other = $dispatcher->dispatch(CreateEvent::class, $brandId, eventAuthData('to-cancel'));
    $other = $dispatcher->dispatch(CancelEvent::class, $other->refresh(), 'weather');
    expect($other->state)->toBe(EventLifecycleState::Cancelled)->and($other->reason_code)->toBe('weather');

    $created = $dispatcher->dispatch(CreateVenue::class, $brandId, new VenueData(
        name: 'Annex',
        addressLine1: 'Zur Schwedenschanze 15',
        addressLine2: null,
        postalCode: '18435',
        city: 'Stralsund',
        countryCode: 'DE',
        latitude: null,
        longitude: null,
        accessNotes: null,
    ));
    expect($created)->toBeInstanceOf(Venue::class);
});

it('answers a sibling brand\'s row with not found and a brand id outside the scope with a refusal, for a brand user', function (): void {
    [$operator] = eventsAdminOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($b);
    $theirs = Event::factory()->create();
    $theirVenue = Venue::factory()->create();
    $this->withBrand($a);
    $user = brandConsoleUser($a, eventAuthAllPermissions());
    eventConsoleSignIn($operator, $user, (string) $a->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(PublishEvent::class, $theirs))->toThrow(ModelNotFoundException::class);
    expect($theirs->refresh()->state)->toBe(EventLifecycleState::Draft);

    $before = Event::withoutBrandScope()->count();
    expect(fn () => $dispatcher->dispatch(CreateEvent::class, (string) $b->getKey(), eventAuthData('leak')))->toThrow(AuthorizationDenied::class);
    expect(fn () => $dispatcher->dispatch(CreateVenue::class, (string) $b->getKey(), VenueData::from($theirVenue)))->toThrow(AuthorizationDenied::class);
    expect(Event::withoutBrandScope()->count())->toBe($before)
        ->and(Venue::withoutBrandScope()->count())->toBe(1);

    expect($dispatcher->dispatch(CreateEvent::class, (string) $a->getKey(), eventAuthData('mine')))->toBeInstanceOf(Event::class);
});

it('applies the console-brand row rule to UpdateVenue: a brand user is refused a sibling brand\'s venue, an operator user is allowed (M1)', function (): void {
    [$operator, $admin] = eventsAdminOperator(eventAuthAllPermissions());
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($b);
    $theirVenue = Venue::factory()->create();
    $this->withBrand($a);
    $mine = Venue::factory()->create();
    $user = brandConsoleUser($a, eventAuthAllPermissions());

    eventConsoleSignIn($operator, $user, (string) $a->getKey());
    $action = app(UpdateVenue::class);
    expect($action)->toBeInstanceOf(AuthorizesRows::class)
        ->and($action->authorize(Actor::fromPrincipal($user), $theirVenue))->toBeFalse()
        ->and($action->authorize(Actor::fromPrincipal($user), $mine))->toBeTrue();

    eventConsoleSignIn($operator, $admin);
    expect($action->authorize(Actor::fromPrincipal($admin), $theirVenue))->toBeTrue();
});

it('returns a created event without days with its state set', function (): void {
    $brand = $this->withBrand();

    $event = app(CreateEvent::class)->handle((string) $brand->getKey(), eventAuthData('no-days'));

    expect($event->state)->toBe(EventLifecycleState::Draft);
});

it('refuses assigning a venue of another brand with the venue_id error and writes no assignment', function (): void {
    [$operator, $admin] = eventsAdminOperator(eventAuthAllPermissions());
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($b);
    $foreignVenue = Venue::factory()->create();
    $this->withBrand($a);
    $event = Event::factory()->create();
    eventConsoleSignIn($operator, $admin);

    try {
        app(ActionDispatcher::class)->dispatch(AssignVenue::class, $event, $foreignVenue, false);
        $this->fail('The assignment of a foreign venue was not refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('venue_id');
    }

    expect(DB::table('event_venues')->where('event_id', $event->id)->count())->toBe(0);
});

it('saves the details and the days in one transaction', function (): void {
    $this->withBrand();
    $event = Event::factory()->create(['name' => 'Before']);

    app(UpdateEventDetails::class)->handle($event, eventAuthData('after-slug', 'After'), [['date' => '2027-05-14', 'label' => 'Day 1']]);
    expect($event->refresh()->name)->toBe('After')
        ->and(EventDay::withoutBrandScope()->where('event_id', $event->id)->count())->toBe(1);

    // null leaves the days as they are
    app(UpdateEventDetails::class)->handle($event->refresh(), eventAuthData('after-slug', 'Again'));
    expect($event->refresh()->name)->toBe('Again')
        ->and(EventDay::withoutBrandScope()->where('event_id', $event->id)->count())->toBe(1);

    // a failure in the days half rolls the details back
    EventBus::listen(EventDaysChanged::class, function (): void {
        throw new RuntimeException('days failed');
    });

    expect(fn () => app(UpdateEventDetails::class)->handle($event->refresh(), eventAuthData('after-slug', 'Lost'), [['date' => '2027-05-20', 'label' => null]]))
        ->toThrow(RuntimeException::class);
    expect($event->refresh()->name)->toBe('Again');
});

it('lets only a named system actor sync event days, and keeps the reschedule Action gone', function (): void {
    $this->withBrand();
    $event = Event::factory()->create();

    app(ActionDispatcher::class)->as(Actor::system('event:test'))->dispatch(SyncEventDays::class, $event, [['date' => '2027-05-14', 'label' => 'Day 1']]);

    expect(EventDay::withoutBrandScope()->where('event_id', $event->id)->count())->toBe(1)
        ->and(class_exists('Konventix\\Event\\Actions\\RescheduleEvent'))->toBeFalse();
});

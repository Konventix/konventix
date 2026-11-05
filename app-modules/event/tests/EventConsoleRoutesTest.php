<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Actions\ArchiveEvent;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventHubLayout;
use Konventix\Event\Models\Venue;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The operator console's write endpoints (addendum §3.2, R19): allow and
 * denial for each of the seven lifecycle routes, the hub save, venue
 * assign/unassign, the sibling-brand 404, the capability-filtered
 * transitions and the atomic event save. Helpers prefixed `eventRoutes`:
 * Pest helpers are process-global (.ai/rules/tests.md). The admin host is in
 * the URL (.ai/rules/tests.md).
 */
const EVENT_ROUTES_HOST = 'http://admin.eventsadmin.test';

/**
 * @return array<string, array{0: string, 1: string, 2: string, 3: EventLifecycleState, 4: array<string, string>}>
 */
function eventRoutesLifecycleCases(): array
{
    return [
        'announce' => ['announce', 'draft', 'event.publish-event', EventLifecycleState::Announced, []],
        'publish' => ['publish', 'draft', 'event.publish-event', EventLifecycleState::Published, []],
        'unpublish' => ['unpublish', 'published', 'event.publish-event', EventLifecycleState::Announced, []],
        'start' => ['start', 'published', 'event.publish-event', EventLifecycleState::Running, []],
        'undo start' => ['undo-start', 'running', 'event.publish-event', EventLifecycleState::Published, []],
        'conclude' => ['conclude', 'running', 'event.publish-event', EventLifecycleState::Concluded, []],
        'cancel' => ['cancel', 'published', 'event.cancel-event', EventLifecycleState::Cancelled, ['reason_code' => 'weather']],
        'archive' => ['archive', 'concluded', 'event.archive-event', EventLifecycleState::Archived, []],
        'archive a called-off event' => ['archive', 'cancelled', 'event.archive-event', EventLifecycleState::Archived, []],
    ];
}

function eventRoutesEvent(string $state): Event
{
    return $state === 'draft' ? Event::factory()->create() : Event::factory()->{$state}()->create();
}

/**
 * A second user holding the given capabilities on an existing operator.
 * `eventsAdminOperator()` creates a new operator with the fixed unique
 * `admin_host` and may be called once per test; a test that needs a second
 * role calls this instead.
 *
 * @param  list<string>  $permissions
 */
function eventRoutesUserWith(Operator $operator, array $permissions): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Routes '.uniqid(),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $user = User::factory()->create();
    $user->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $user;
}

it('runs each lifecycle endpoint for a holder of its capability', function (string $route, string $state, string $capability, EventLifecycleState $expected, array $body): void {
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'event.view-events', $capability]);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $event = eventRoutesEvent($state);

    $this->actingAs($admin)
        ->post(EVENT_ROUTES_HOST."/admin/events/{$event->id}/{$route}", $body)
        ->assertRedirect();

    expect($event->refresh()->state)->toBe($expected);
})->with(eventRoutesLifecycleCases());

it('refuses each lifecycle endpoint to a viewer without its capability and leaves the state', function (string $route, string $state, string $capability, EventLifecycleState $expected, array $body): void {
    [$operator, $viewer] = eventsAdminOperator(['platform.access-admin', 'event.view-events']);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $event = eventRoutesEvent($state);
    $before = $event->state;

    $this->actingAs($viewer)
        ->post(EVENT_ROUTES_HOST."/admin/events/{$event->id}/{$route}", $body)
        ->assertForbidden();

    expect($event->refresh()->state)->toBe($before);
})->with(eventRoutesLifecycleCases());

it('answers a lifecycle request for an unknown event with 404 and for a sibling brand\'s event with 404', function (): void {
    [$operator] = eventsAdminOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($b);
    $theirs = Event::factory()->create();
    $user = brandConsoleUser($a, ['platform.access-admin', 'event.view-events', 'event.publish-event']);

    $this->actingAs($user)
        ->post(EVENT_ROUTES_HOST.'/admin/events/01ARZ3NDEKTSV4RRFFQ69G5FAV/publish')
        ->assertNotFound();
    $this->actingAs($user)
        ->post(EVENT_ROUTES_HOST."/admin/events/{$theirs->id}/publish")
        ->assertNotFound();

    expect($theirs->refresh()->state)->toBe(EventLifecycleState::Draft);
});

it('answers the event pages of a sibling brand with 404 for a brand user', function (): void {
    [$operator] = eventsAdminOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($b);
    $theirs = Event::factory()->create();
    $user = brandConsoleUser($a, ['platform.access-admin', 'event.view-events', 'event.update-event']);

    foreach (["/admin/events/{$theirs->id}", "/admin/events/{$theirs->id}/edit", "/admin/events/{$theirs->id}/hub"] as $path) {
        $this->actingAs($user)->get(EVENT_ROUTES_HOST.$path)->assertNotFound();
    }
});

it('offers only the lifecycle transitions the user may run, and never a reschedule', function (): void {
    [$operator, $publisher] = eventsAdminOperator(['platform.access-admin', 'event.view-events', 'event.publish-event']);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $draft = Event::factory()->create();
    $published = Event::factory()->published()->create();
    $running = Event::factory()->running()->create();
    $concluded = Event::factory()->concluded()->create();

    $transitions = fn (Event $event): array => $this->actingAs($publisher)
        ->get(EVENT_ROUTES_HOST."/admin/events/{$event->id}")
        ->assertOk()
        ->viewData('page')['props']['transitions'];

    expect($transitions($draft))->toBe(['announce', 'publish'])
        ->and($transitions($published))->toBe(['start', 'unpublish'])
        // #672: a running event can take its start back; conclude and cancel stay one-way.
        ->and($transitions($running))->toBe(['undo-start', 'conclude'])
        ->and($transitions($concluded))->toBe([]);

    $everything = eventRoutesUserWith($operator, ['platform.access-admin', 'event.view-events', 'event.publish-event', 'event.cancel-event', 'event.archive-event']);

    $this->actingAs($everything)
        ->get(EVENT_ROUTES_HOST."/admin/events/{$published->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('transitions', fn ($list): bool => collect($list)->all() === ['start', 'unpublish', 'cancel']));
    $this->actingAs($everything)
        ->get(EVENT_ROUTES_HOST."/admin/events/{$concluded->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('transitions', fn ($list): bool => collect($list)->all() === ['archive']));
});

it('offers Conclude for a published or announced event whose end has passed, and concludes it in one step (D-EVT-17)', function (): void {
    [$operator, $publisher] = eventsAdminOperator(['platform.access-admin', 'event.view-events', 'event.publish-event']);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $over = ['starts_at' => '2020-05-01 10:00:00', 'ends_at' => '2020-05-02 18:00:00', 'timezone' => 'Europe/Berlin'];
    $ahead = ['starts_at' => '2099-05-01 10:00:00', 'ends_at' => '2099-05-02 18:00:00', 'timezone' => 'Europe/Berlin'];
    $publishedOver = Event::factory()->published()->create($over);
    $announcedOver = Event::factory()->announced()->create($over);
    $publishedAhead = Event::factory()->published()->create($ahead);
    $announcedAhead = Event::factory()->announced()->create($ahead);

    $transitions = fn (Event $event): array => $this->actingAs($publisher)
        ->get(EVENT_ROUTES_HOST."/admin/events/{$event->id}")
        ->assertOk()
        ->viewData('page')['props']['transitions'];

    expect($transitions($publishedOver))->toBe(['start', 'conclude', 'unpublish'])
        ->and($transitions($announcedOver))->toBe(['publish', 'conclude'])
        ->and($transitions($publishedAhead))->toBe(['start', 'unpublish'])
        ->and($transitions($announcedAhead))->toBe(['publish']);

    $this->actingAs($publisher)
        ->post(EVENT_ROUTES_HOST."/admin/events/{$publishedOver->id}/conclude")
        ->assertRedirect();
    $this->actingAs($publisher)
        ->post(EVENT_ROUTES_HOST."/admin/events/{$announcedOver->id}/conclude")
        ->assertRedirect();

    expect($publishedOver->refresh()->state)->toBe(EventLifecycleState::Concluded)
        ->and($announcedOver->refresh()->state)->toBe(EventLifecycleState::Concluded)
        ->and($transitions($publishedOver))->toBe([])
        ->and($publishedAhead->refresh()->state)->toBe(EventLifecycleState::Published);
});

it('saves the hub layout for a holder of update-event and refuses a viewer', function (): void {
    [$operator, $editor] = eventsAdminOperator(['platform.access-admin', 'event.update-event']);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $event = Event::factory()->create();
    $payload = ['cards' => [['key' => 'content.announcements', 'visible' => false]], 'hubReplacesHome' => true];
    $other = Event::factory()->create();

    $this->actingAs($editor)
        ->put(EVENT_ROUTES_HOST."/admin/events/{$event->id}/hub", $payload)
        ->assertRedirect();
    expect(EventHubLayout::withoutBrandScope()->where('event_id', $event->id)->value('hub_replaces_home'))->toBeTrue();

    $viewer = eventRoutesUserWith($operator, ['platform.access-admin', 'event.view-events']);

    $this->actingAs($viewer)
        ->put(EVENT_ROUTES_HOST."/admin/events/{$other->id}/hub", $payload)
        ->assertForbidden();
    expect(EventHubLayout::withoutBrandScope()->where('event_id', $other->id)->exists())->toBeFalse();
});

it('assigns and unassigns a venue for a holder of update-event and refuses one without it', function (): void {
    [$operator, $editor] = eventsAdminOperator(['platform.access-admin', 'event.view-events', 'event.view-venues', 'event.update-event']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $event = Event::factory()->create();
    $venue = Venue::factory()->create();

    $this->actingAs($editor)
        ->post(EVENT_ROUTES_HOST."/admin/events/{$event->id}/venues", ['venue_id' => $venue->id, 'is_primary' => true])
        ->assertRedirect();
    expect(DB::table('event_venues')->where('event_id', $event->id)->where('venue_id', $venue->id)->where('brand_id', $brand->getKey())->count())->toBe(1);

    $this->actingAs($editor)
        ->delete(EVENT_ROUTES_HOST."/admin/events/{$event->id}/venues/{$venue->id}")
        ->assertRedirect();
    expect(DB::table('event_venues')->where('event_id', $event->id)->count())->toBe(0);

    $viewer = eventRoutesUserWith($operator, ['platform.access-admin', 'event.view-events', 'event.view-venues']);

    $this->actingAs($viewer)
        ->post(EVENT_ROUTES_HOST."/admin/events/{$event->id}/venues", ['venue_id' => $venue->id])
        ->assertForbidden();
    expect(DB::table('event_venues')->where('event_id', $event->id)->count())->toBe(0);
});

it('keeps answering the venue_id error for a venue of another brand when an operator user assigns it', function (): void {
    [$operator, $editor] = eventsAdminOperator(['platform.access-admin', 'event.view-events', 'event.view-venues', 'event.update-event']);
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($b);
    $foreign = Venue::factory()->create();
    $this->withBrand($a);
    $event = Event::factory()->create();

    $this->actingAs($editor)
        ->from(EVENT_ROUTES_HOST."/admin/events/{$event->id}/edit")
        ->post(EVENT_ROUTES_HOST."/admin/events/{$event->id}/venues", ['venue_id' => $foreign->id])
        ->assertSessionHasErrors('venue_id');
    expect(DB::table('event_venues')->where('event_id', $event->id)->count())->toBe(0);
});

it('saves nothing when the day list of an event save is invalid', function (): void {
    [$admin, $event, $payload] = eventsAdminEditable();
    $name = $event->name;

    $this->actingAs($admin)
        ->from(EVENT_ROUTES_HOST."/admin/events/{$event->id}/edit")
        ->put(EVENT_ROUTES_HOST."/admin/events/{$event->id}", [
            ...$payload,
            'name' => 'Renamed in the same request',
            'days' => [['date' => 'not-a-date', 'label' => null]],
        ])
        ->assertSessionHasErrors('days.0.date');

    expect($event->refresh()->name)->toBe($name);
});

it('offers Archive for a concluded or a cancelled event and nothing for an archived one', function (): void {
    [$operator] = eventsAdminOperator(['platform.access-admin', 'event.view-events']);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $concluded = Event::factory()->concluded()->create();
    $cancelled = Event::factory()->cancelled()->create();
    $archived = Event::factory()->archived()->create();
    $archiver = eventRoutesUserWith($operator, ['platform.access-admin', 'event.view-events', 'event.archive-event']);
    $viewer = eventRoutesUserWith($operator, ['platform.access-admin', 'event.view-events']);

    $transitions = fn (User $user, Event $event): array => $this->actingAs($user)
        ->get(EVENT_ROUTES_HOST."/admin/events/{$event->id}")
        ->assertOk()
        ->viewData('page')['props']['transitions'];

    // ArchiveEvent is legal from both, so the dashboard offers it for both.
    expect($transitions($archiver, $concluded))->toBe(['archive'])
        ->and($transitions($archiver, $cancelled))->toBe(['archive'])
        ->and($transitions($archiver, $archived))->toBe([])
        // ... and only to a user who holds the capability.
        ->and($transitions($viewer, $cancelled))->toBe([]);
});

it('offers Archive in exactly the states ArchiveEvent accepts', function (string $state): void {
    [$operator] = eventsAdminOperator(['platform.access-admin', 'event.view-events']);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $archiver = eventRoutesUserWith($operator, ['platform.access-admin', 'event.view-events', 'event.archive-event']);
    $event = eventRoutesEvent($state);

    $offered = $this->actingAs($archiver)
        ->get(EVENT_ROUTES_HOST."/admin/events/{$event->id}")
        ->assertOk()
        ->viewData('page')['props']['transitions'];

    try {
        (new ArchiveEvent)->handle($event);
        $accepted = true;
    } catch (IllegalEventStateTransitionException) {
        $accepted = false;
    }

    // The dashboard renders exactly this list as buttons: a state the Action
    // accepts but the list leaves out is a button nobody can press (a
    // cancelled event could not be archived from the console), and one the
    // list offers but the Action refuses is a button that fails.
    expect(in_array('archive', $offered, true))->toBe($accepted);
})->with(['draft', 'announced', 'published', 'running', 'concluded', 'cancelled', 'archived']);

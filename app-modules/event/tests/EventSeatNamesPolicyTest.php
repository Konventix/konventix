<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event as EventBus;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\UpdateEventDetails;
use Konventix\Event\Data\EventData;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Event\Models\Event;
use Konventix\Event\Support\EventStateAnnouncer;

/**
 * ADR-0089 §2: the per-event switch for names on the public seat plan travels
 * as a contract event in the shape of `EventAttendeeListPolicyChanged` — the
 * complete current value, at creation and on every change — because Resources
 * draws the plan from its own projection and may not read `events` (ADR-0004).
 *
 * Helper prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
function seatNamesEventData(bool $seatNamesPublic = false, string $slug = 'sxlan-2029'): EventData
{
    return new EventData(
        name: 'SXLan 2029',
        slug: $slug,
        description: null,
        startsAt: '2029-05-12 18:00:00',
        endsAt: '2029-05-14 14:00:00',
        timezone: 'Europe/Berlin',
        visibility: EventVisibility::Public,
        reentryPolicy: ReentryPolicy::Unlimited,
        seatNamesPublic: $seatNamesPublic,
    );
}

it('defaults a new event to no names on the plan and says so at creation', function (): void {
    $brand = $this->withBrand();

    EventBus::fake([EventSeatNamesPolicyChanged::class]);

    $event = app(CreateEvent::class)->handle($brand->getKey(), seatNamesEventData());

    expect($event->seat_names_public)->toBeFalse();

    EventBus::assertDispatched(
        EventSeatNamesPolicyChanged::class,
        fn (EventSeatNamesPolicyChanged $e): bool => $e->eventId === $event->getKey()
            && $e->brandId === $brand->getKey()
            && $e->seatNamesPublic === false,
    );
});

it('emits the complete current value when the switch changes, in both directions', function (): void {
    $brand = $this->withBrand();
    $event = app(CreateEvent::class)->handle($brand->getKey(), seatNamesEventData());

    EventBus::fake([EventSeatNamesPolicyChanged::class]);

    app(UpdateEventDetails::class)->handle($event, seatNamesEventData(true));
    expect($event->fresh()->seat_names_public)->toBeTrue();

    app(UpdateEventDetails::class)->handle($event->fresh(), seatNamesEventData(false));
    expect($event->fresh()->seat_names_public)->toBeFalse();

    $values = [];
    EventBus::assertDispatchedTimes(EventSeatNamesPolicyChanged::class, 2);
    EventBus::assertDispatched(EventSeatNamesPolicyChanged::class, function (EventSeatNamesPolicyChanged $e) use (&$values): bool {
        $values[] = $e->seatNamesPublic;

        return true;
    });

    expect($values)->toBe([true, false]);
});

it('stays silent on an update that leaves the switch alone', function (): void {
    $brand = $this->withBrand();
    $event = app(CreateEvent::class)->handle($brand->getKey(), seatNamesEventData(true));

    EventBus::fake([EventSeatNamesPolicyChanged::class]);

    app(UpdateEventDetails::class)->handle($event, seatNamesEventData(true, slug: 'renamed'));

    EventBus::assertNotDispatched(EventSeatNamesPolicyChanged::class);
});

it('restates the switch when an event is announced for a replay', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->create(['seat_names_public' => true]);

    EventBus::fake([EventSeatNamesPolicyChanged::class]);

    EventStateAnnouncer::announce($event->fresh(), false);

    EventBus::assertDispatched(
        EventSeatNamesPolicyChanged::class,
        fn (EventSeatNamesPolicyChanged $e): bool => $e->eventId === $event->getKey()
            && $e->brandId === $brand->getKey()
            && $e->seatNamesPublic === true,
    );
});

it('saves the switch from the editor form on the admin host and hands it back to the editor', function (): void {
    [$admin, $event, $payload] = eventsAdminEditable();

    EventBus::fake([EventSeatNamesPolicyChanged::class]);

    $this->actingAs($admin)
        ->put("http://admin.eventsadmin.test/admin/events/{$event->id}", [...$payload, 'seatNamesPublic' => true])
        ->assertRedirect();

    expect($event->fresh()->seat_names_public)->toBeTrue();

    EventBus::assertDispatched(
        EventSeatNamesPolicyChanged::class,
        fn (EventSeatNamesPolicyChanged $e): bool => $e->eventId === $event->id && $e->seatNamesPublic === true,
    );

    $this->actingAs($admin)
        ->get("http://admin.eventsadmin.test/admin/events/{$event->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/events/Edit')
            ->where('event.seatNamesPublic', true));
});

it('reads a form that does not mention the switch as off', function (): void {
    [$admin, $event, $payload] = eventsAdminEditable();
    $event->forceFill(['seat_names_public' => true])->save();

    $this->actingAs($admin)
        ->put("http://admin.eventsadmin.test/admin/events/{$event->id}", $payload)
        ->assertRedirect();

    expect($event->fresh()->seat_names_public)->toBeFalse();
});

it('saves the attendees\' switch beside the public one and carries both on the same event (#817)', function (): void {
    [$admin, $event, $payload] = eventsAdminEditable();

    EventBus::fake([EventSeatNamesPolicyChanged::class]);

    $this->actingAs($admin)
        ->put("http://admin.eventsadmin.test/admin/events/{$event->id}", [...$payload, 'seatNamesAttendees' => true])
        ->assertRedirect();

    expect($event->fresh()->seat_names_attendees)->toBeTrue()
        ->and($event->fresh()->seat_names_public)->toBeFalse();

    EventBus::assertDispatched(
        EventSeatNamesPolicyChanged::class,
        fn (EventSeatNamesPolicyChanged $e): bool => $e->eventId === $event->id && $e->seatNamesPublic === false && $e->seatNamesAttendees === true,
    );

    $this->actingAs($admin)
        ->get("http://admin.eventsadmin.test/admin/events/{$event->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/events/Edit')
            ->where('event.seatNamesAttendees', true));
});

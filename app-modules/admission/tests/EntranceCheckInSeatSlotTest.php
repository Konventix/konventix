<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Models\Plan;

/**
 * F3c (D-RES-04): the door's check-in page carries the
 * `admission.entrance.check-in` UI slot (ADR-0003), resolved with the event's
 * brand in context — the admin host has none. Resources fills it with its seat
 * locator for a desk account that may look at the hall; for one that may not,
 * for an event with no published plan, and for a brand that switched the module
 * off, the page carries nothing at all. Admission reads nothing from Resources:
 * the plan's row builders are Resources' tests/Helpers.php, loaded for every
 * worker by tests/Pest.php.
 */
const SEAT_SLOT_DESK = ['platform.access-admin', 'admission.check-in-attendees'];

/**
 * @return array{eventId: string, dayId: string}
 */
function seatSlotEvent(Brand $brand, bool $published = true): array
{
    $event = attendeeFixture($brand);
    Plan::factory()->create([
        'event_id' => $event['eventId'],
        'published_at' => $published ? now() : null,
    ]);

    return $event;
}

it('carries Resources\' seat locator for a desk account that may look at the hall', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $event = seatSlotEvent($brand);
    [$operator, $admin] = entranceConsole($brand, [...SEAT_SLOT_DESK, 'resources.view-resources']);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('slots', 1)
            ->where('slots.0.module', 'resources')
            ->where('slots.0.component', 'resources/SeatLocatorPanel')
            ->where('slots.0.props', [
                'eventId' => $event['eventId'],
                'kind' => 'admission',
                'surface' => 'admission-desk',
                'available' => true,
            ]));
});

it('carries nothing for a desk account without view-resources: no panel, no error', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $event = seatSlotEvent($brand);
    [$operator, $admin] = entranceConsole($brand, SEAT_SLOT_DESK);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('slots', []));
});

it('carries nothing for an event without a published plan', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $event = seatSlotEvent($brand, published: false);
    [$operator, $admin] = entranceConsole($brand, [...SEAT_SLOT_DESK, 'resources.view-resources']);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('slots', []));
});

it('carries nothing for a brand that switched Resources off', function (): void {
    $brand = $this->withBrand();
    $event = seatSlotEvent($brand);
    [$operator, $admin] = entranceConsole($brand, [...SEAT_SLOT_DESK, 'resources.view-resources']);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('slots', []));
});

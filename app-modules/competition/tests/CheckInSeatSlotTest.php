<?php

declare(strict_types=1);

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Models\Plan;

/**
 * F3c (D-RES-04): the desk's check-in list carries the
 * `competition.desk.check-in` UI slot (ADR-0003), resolved with the
 * competition's brand in context — the admin host has none. Resources fills it
 * with its seat locator for a desk account that may look at the hall; for one
 * that may not, for an event with no published plan, and for a brand that
 * switched the module off, the page carries nothing at all. Competition reads
 * nothing from Resources. Every row is created before the admin-host request
 * (.ai/rules/tests.md).
 */
const SEAT_SLOT_COMPETITION_DESK = [
    'platform.access-admin',
    'competition.view-competitions',
    'competition.check-in-entrants',
];

/**
 * @return array{competition: Competition, eventId: string}
 */
function checkInSeatSlotCompetition(Brand $brand, bool $published = true): array
{
    $eventId = competitionConsoleEvent($brand);
    $competition = Competition::factory()->create([
        'discipline_id' => Discipline::factory()->create()->getKey(),
        'event_id' => $eventId,
    ]);
    Plan::factory()->create([
        'event_id' => $eventId,
        'published_at' => $published ? now() : null,
    ]);

    return ['competition' => $competition, 'eventId' => $eventId];
}

function checkInSeatSlotUrl(Competition $competition): string
{
    return 'http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/check-in';
}

it('carries Resources\' seat locator for a desk account that may look at the hall', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $this->activateModule('resources', $brand);
    ['competition' => $competition, 'eventId' => $eventId] = checkInSeatSlotCompetition($brand);
    [, $admin] = competitionOperator([...SEAT_SLOT_COMPETITION_DESK, 'resources.view-resources']);

    $this->actingAs($admin)
        ->get(checkInSeatSlotUrl($competition))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/competitions/desk/CheckIn')
            ->has('slots', 1)
            ->where('slots.0.module', 'resources')
            ->where('slots.0.component', 'resources/SeatLocatorPanel')
            ->where('slots.0.props', [
                'eventId' => $eventId,
                'kind' => 'user',
                'surface' => 'competition-desk',
                'available' => true,
            ]));
});

it('carries nothing for a desk account without view-resources: no panel, no error', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $this->activateModule('resources', $brand);
    ['competition' => $competition] = checkInSeatSlotCompetition($brand);
    [, $admin] = competitionOperator(SEAT_SLOT_COMPETITION_DESK);

    $this->actingAs($admin)
        ->get(checkInSeatSlotUrl($competition))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('slots', []));
});

it('carries nothing for an event without a published plan', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $this->activateModule('resources', $brand);
    ['competition' => $competition] = checkInSeatSlotCompetition($brand, published: false);
    [, $admin] = competitionOperator([...SEAT_SLOT_COMPETITION_DESK, 'resources.view-resources']);

    $this->actingAs($admin)
        ->get(checkInSeatSlotUrl($competition))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('slots', []));
});

it('carries nothing for a brand that switched Resources off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    ['competition' => $competition] = checkInSeatSlotCompetition($brand);
    [, $admin] = competitionOperator([...SEAT_SLOT_COMPETITION_DESK, 'resources.view-resources']);

    $this->actingAs($admin)
        ->get(checkInSeatSlotUrl($competition))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('slots', []));
});

it('carries the same seat locator on the tournament desk, for a match\'s "Show seats" (#819)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $this->activateModule('resources', $brand);
    ['competition' => $competition] = checkInSeatSlotCompetition($brand);
    [, $looks] = competitionOperator([...SEAT_SLOT_COMPETITION_DESK, 'resources.view-resources']);
    [, $blind] = competitionOperator(SEAT_SLOT_COMPETITION_DESK);
    $desk = 'http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/desk';

    $this->actingAs($looks)->get($desk)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/competitions/desk/Desk')
            ->has('slots', 1)
            ->where('slots.0.component', 'resources/SeatLocatorPanel'));

    $this->actingAs($blind)->get($desk)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('slots', []));
});

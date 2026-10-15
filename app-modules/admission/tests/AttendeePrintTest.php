<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Platform\Models\Operator;

/**
 * The attendee print view (#103): every row on one page whatever the page
 * size, the list's search, filters and sort honoured through the query
 * string, seat or name order only, and the list's own gate and operator
 * scope.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

it('puts every ticket on one page, however many there are', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    foreach (range(1, 30) as $n) {
        attendeeTicket($brand, $event['eventId'], holder: ticketPerson(['display_name' => sprintf('Gast %02d', $n)]));
    }
    [$operator, $admin] = attendeeConsoleOperator($brand);

    // Derivation: 30 tickets, the list's default page is 25 and the print view takes all of them.
    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], [], '/print'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/attendees/Print')
            ->where('event.name', 'Kon Fest 2026')
            ->has('rows', 30)
            ->where('rows.0.holderName', 'Gast 01')
            ->where('sort', 'name'));
});

it('honours search, filters and the seat sort of the list', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $s = attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    // Derivation: the Weekend Pass tickets are `a` (A-10) and `b` (A-2); natural seat order puts `b` first.
    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], ['ticket_type' => 'Weekend Pass', 'sort' => 'seat'], '/print'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('rows', 2)
            ->where('rows.0.admissionId', $s['b']->id)
            ->where('rows.0.seat', 'A-2')
            ->where('rows.1.admissionId', $s['a']->id)
            ->where('sort', 'seat')
            ->where('filters.ticket_type', 'Weekend Pass'));

    app()->forgetScopedInstances();

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], ['search' => 'Dora'], '/print'))
        ->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.admissionId', $s['d']->id));
});

it('offers no activity sort: an unknown sort falls back to name', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    attendeeTicket($brand, $event['eventId'], holder: ticketPerson());
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], ['sort' => 'activity'], '/print'))
        ->assertInertia(fn (Assert $page) => $page->where('sort', 'name'));
});

it('is 403 without the list\'s capability', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = attendeeConsoleOperator($brand, ['platform.access-admin']);

    $this->actingAs($admin)->get(attendeeListUrl($operator, $event['eventId'], [], '/print'))->assertForbidden();
});

it('is 404 for another operator\'s event and for an event without a summary', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = attendeeConsoleOperator($brand);
    $stranger = Operator::factory()->create();
    [$strangerOperator, $strangerAdmin] = attendeeConsoleOperator($brand, operator: $stranger, host: 'admin.elsewhere.test');

    $this->actingAs($strangerAdmin)
        ->get(attendeeListUrl($strangerOperator, $event['eventId'], [], '/print'))
        ->assertNotFound();

    app()->forgetScopedInstances();

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, (string) Str::ulid(), [], '/print'))
        ->assertNotFound();
});

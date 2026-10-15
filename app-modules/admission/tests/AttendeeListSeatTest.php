<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The attendee list's seat column, seat sort and the ticket-type and seat-category
 * filters (#103). A ticket shows its own seat, else the places its registration
 * holds without a binding; unseated tickets sort last, refs sort naturally
 * (A-2 before A-10).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

it('shows the ticket\'s own seat, else its registration\'s unbound seats, else nothing', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $scene = attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], ['sort' => 'seat']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('attendees.data.0.admissionId', $scene['b']->id)
            ->where('attendees.data.0.seat', 'A-2')
            ->where('attendees.data.0.seatCategory', 'Premium')
            ->where('attendees.data.2.seat', 'B-1')
            ->where('attendees.data.2.seatCategory', 'Standard')
            ->where('attendees.data.3.admissionId', $scene['d']->id)
            ->where('attendees.data.3.seat', null)
            ->where('attendees.data.3.seatCategory', null));
});

it('sorts by seat naturally with unseated last, in both directions', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $s = attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    // Derivation: natural order A-2 < A-10 < B-1, then the seatless one.
    expect(attendeeSeatIds($this, $operator, $admin, $event['eventId'], ['sort' => 'seat', 'dir' => 'asc']))
        ->toBe([$s['b']->id, $s['a']->id, $s['c']->id, $s['d']->id]);

    // Descending reverses the seats; unseated stays last.
    expect(attendeeSeatIds($this, $operator, $admin, $event['eventId'], ['sort' => 'seat', 'dir' => 'desc']))
        ->toBe([$s['c']->id, $s['a']->id, $s['b']->id, $s['d']->id]);
});

it('filters by ticket type and by seat category, including a registration\'s unbound seat', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $s = attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    expect(attendeeSeatIds($this, $operator, $admin, $event['eventId'], ['ticket_type' => 'Weekend Pass', 'sort' => 'seat']))
        ->toBe([$s['b']->id, $s['a']->id]);

    expect(attendeeSeatIds($this, $operator, $admin, $event['eventId'], ['seat_type' => $s['premium'], 'sort' => 'seat']))
        ->toBe([$s['b']->id, $s['a']->id]);

    expect(attendeeSeatIds($this, $operator, $admin, $event['eventId'], ['seat_type' => $s['standard']]))
        ->toBe([$s['c']->id]);

    expect(attendeeSeatIds($this, $operator, $admin, $event['eventId'], ['seat_type' => $s['standard'], 'ticket_type' => 'Weekend Pass']))
        ->toBe([]);
});

it('offers the ticket types and seat categories of this event as filter options', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $s = attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ticketTypes', ['Day Ticket', 'Weekend Pass'])
            ->where('seatTypes', [
                ['id' => $s['premium'], 'name' => 'Premium'],
                ['id' => $s['standard'], 'name' => 'Standard'],
            ]));
});

<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Models\Admission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The attendee list's seat column, seat sort and the ticket-type and seat-category
 * filters (#103). A ticket shows its own seat, else the places its registration
 * holds without a binding; unseated tickets sort last, refs sort naturally
 * (A-2 before A-10).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

/**
 * Four tickets: `a` bound to A-10 (Premium), `b` bound to A-2 (Premium), `c`
 * without its own seat but its registration holds B-1 unbound (Standard),
 * `d` seatless. `a` and `b` are "Weekend Pass", `c` "Day Ticket", `d` "Day Ticket".
 *
 * @return array{a: Admission, b: Admission, c: Admission, d: Admission, premium: string, standard: string}
 */
function attendeeSeatScene(Brand $brand, string $eventId): array
{
    $premium = (string) Str::ulid();
    $standard = (string) Str::ulid();

    $a = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Anna']), typeName: 'Weekend Pass');
    $b = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Berta']), typeName: 'Weekend Pass');
    $c = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Carla']), typeName: 'Day Ticket');
    $d = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Dora']), typeName: 'Day Ticket');

    attendeeSeatBook($brand, $eventId, (string) $a->registration_id, $a->id, 'A-10', $premium, 'Premium');
    attendeeSeatBook($brand, $eventId, (string) $b->registration_id, $b->id, 'A-2', $premium, 'Premium');
    attendeeSeatBook($brand, $eventId, (string) $c->registration_id, null, 'B-1', $standard, 'Standard');

    return compact('a', 'b', 'c', 'd', 'premium', 'standard');
}

/** @param  array<string, string>  $query */
function attendeeSeatIds(object $test, Operator $operator, User $admin, string $eventId, array $query): array
{
    $ids = [];

    $test->actingAs($admin)
        ->get(attendeeListUrl($operator, $eventId, $query))
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$ids): void {
            $ids = collect($page->toArray()['props']['attendees']['data'])->pluck('admissionId')->all();
        });
    app()->forgetScopedInstances();

    return $ids;
}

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

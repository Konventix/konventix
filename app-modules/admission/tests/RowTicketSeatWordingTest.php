<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Documents\TicketDocumentRenderer;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionRegistrationSeat;
use Konventix\Admission\Models\AdmissionSeat;
use Konventix\Admission\Support\BuildTicketManager;
use Konventix\Admission\Support\SeatWording;
use Konventix\Admission\Support\TicketSeats;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Events\ResourceBookingStanding;

/**
 * How a ticket says where its holder sits when the seat is in a row
 * (ADR-0090, D-RES-14, #615): "Reihe 3, Platz 4" for a seat the holder
 * picked, "Reihe 3 – Platz noch nicht gewählt" while the registration holds a
 * whole row and the holder has not — on the ticket page, in the PDF, in the
 * attendee list and in the manager's rows, all from the one wording and from
 * this module's own read models (ADR-0004).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

it('words a seat in a row, a seat alone, and a row nobody has picked in yet', function (): void {
    expect(SeatWording::picked('Reihe 3', '4'))->toBe('Reihe 3, place 4')
        ->and(SeatWording::picked(null, 'A-12'))->toBe('A-12')
        ->and(SeatWording::picked('', 'A-12'))->toBe('A-12')
        ->and(SeatWording::unpicked('Reihe 3'))->toBe('Reihe 3 – place not chosen yet')
        ->and(SeatWording::of('Reihe 3', '4'))->toBe('Reihe 3, place 4')
        ->and(SeatWording::of('Reihe 3', null))->toBe('Reihe 3 – place not chosen yet')
        ->and(SeatWording::of(null, null))->toBeNull();
});

it('words it in German as "Reihe 3, Platz 4" and "Reihe 3 – Platz noch nicht gewählt"', function (): void {
    app()->setLocale('de');

    expect(SeatWording::picked('Reihe 3', '4'))->toBe('Reihe 3, Platz 4')
        ->and(SeatWording::unpicked('Reihe 3'))->toBe('Reihe 3 – Platz noch nicht gewählt');
});

it('names the one row all of a registration\'s unbound places are in, and no row otherwise', function (): void {
    $seat = fn (?string $id, ?string $label): object => (object) ['seat_row_id' => $id, 'seat_row_label' => $label];

    expect(SeatWording::singleRowOf([$seat('r1', 'Reihe 3'), $seat('r1', 'Reihe 3')]))->toBe('Reihe 3')
        ->and(SeatWording::singleRowOf([$seat('r1', 'Reihe 3'), $seat('r2', 'Reihe 4')]))->toBeNull()
        // A table extra beside a row is not a row ticket's seat.
        ->and(SeatWording::singleRowOf([$seat('r1', 'Reihe 3'), $seat(null, null)]))->toBeNull()
        ->and(SeatWording::singleRowOf([$seat(null, null)]))->toBeNull()
        ->and(SeatWording::singleRowOf([]))->toBeNull();
});

it('projects the row of a confirmed or standing booking, bound to a ticket or not', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();
    $admissionId = (string) Str::ulid();

    $rowId = (string) Str::ulid();

    attendeeSeatBook($brand, $eventId, $registrationId, $admissionId, 'A-04', (string) Str::ulid(), 'Seat', $rowId, 'Reihe 3');
    attendeeSeatBook($brand, $eventId, $registrationId, null, 'A-05', (string) Str::ulid(), 'Seat', $rowId, 'Reihe 3');

    $bound = AdmissionSeat::query()->where('admission_id', $admissionId)->sole();
    $unbound = AdmissionRegistrationSeat::query()->where('registration_id', $registrationId)->sole();

    expect($bound->seat_row_id)->toBe($rowId)
        ->and($bound->seat_row_label)->toBe('Reihe 3')
        ->and($unbound->seat_row_id)->toBe($rowId)
        ->and($unbound->seat_row_label)->toBe('Reihe 3');

    // The backfill carries it too: a seat projected before rows existed learns its row.
    $old = AdmissionSeat::query()->where('admission_id', $admissionId)->sole();
    $old->forceFill(['seat_row_id' => null, 'seat_row_label' => null])->save();

    event(new ResourceBookingStanding(
        bookingId: $old->booking_id,
        resourceId: (string) Str::ulid(),
        brandId: $brand->id,
        holderType: 'registration',
        holderId: $registrationId,
        registrationId: $registrationId,
        quantity: 1,
        startsAt: now()->toIso8601String(),
        endsAt: now()->addDay()->toIso8601String(),
        confirmedAt: now()->toIso8601String(),
        eventId: $eventId,
        resourceTypeId: (string) Str::ulid(),
        claimId: (string) Str::ulid(),
        label: 'Seat A-04',
        ref: 'A-04',
        admissionId: $admissionId,
        seatRowId: $rowId,
        seatRowLabel: 'Reihe 3',
    ));

    expect($old->refresh()->seat_row_label)->toBe('Reihe 3');
});

it('leaves a place in no row as it was', function (): void {
    $brand = $this->withBrand();
    $admissionId = (string) Str::ulid();

    attendeeSeatBook($brand, (string) Str::ulid(), (string) Str::ulid(), $admissionId, 'A-04', (string) Str::ulid(), 'Seat');

    $seat = AdmissionSeat::query()->where('admission_id', $admissionId)->sole();

    expect($seat->seat_row_id)->toBeNull()
        ->and($seat->seat_row_label)->toBeNull();
});

/**
 * A row ticket of three: `picker` holds the ticket bound to A-04 of "Reihe 3",
 * `waiting` holds one that has not picked; the registration holds A-05 and A-06
 * of the same row unbound.
 *
 * @return array{picker: Admission, waiting: Admission, registrationId: string, eventId: string}
 */
function rowTicketScene(Brand $brand, string $eventId): array
{
    $pia = User::factory()->create();
    $willi = User::factory()->create();
    $picker = attendeeTicket($brand, $eventId, holder: ticketPerson(['id' => $pia->id, 'display_name' => 'Pia Picker', 'username' => 'pia']), typeName: 'Clan ticket');
    $registrationId = (string) $picker->registration_id;
    $waiting = attendeeTicket($brand, $eventId, holder: ticketPerson(['id' => $willi->id, 'display_name' => 'Willi Wartend', 'username' => 'willi']), overrides: ['registration_id' => $registrationId]);
    $type = (string) Str::ulid();
    $rowId = (string) Str::ulid();

    attendeeSeatBook($brand, $eventId, $registrationId, $picker->id, 'A-04', $type, 'Seat', $rowId, 'Reihe 3');
    attendeeSeatBook($brand, $eventId, $registrationId, null, 'A-05', $type, 'Seat', $rowId, 'Reihe 3');
    attendeeSeatBook($brand, $eventId, $registrationId, null, 'A-06', $type, 'Seat', $rowId, 'Reihe 3');

    return compact('picker', 'waiting', 'registrationId', 'eventId');
}

it('gives each ticket of a row ticket its own wording: the seat in the row, or the row alone', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $scene = rowTicketScene($brand, $event['eventId']);

    $seats = app(TicketSeats::class)->for([$scene['picker'], $scene['waiting']]);

    expect($seats[$scene['picker']->id]->wording)->toBe('Reihe 3, place A-04')
        ->and($seats[$scene['picker']->id]->rowLabel)->toBe('Reihe 3')
        ->and($seats[$scene['picker']->id]->placeLabel)->toBe('A-04')
        ->and($seats[$scene['waiting']->id]->wording)->toBe('Reihe 3 – place not chosen yet')
        ->and($seats[$scene['waiting']->id]->bookingId)->toBeNull()
        ->and($seats[$scene['waiting']->id]->placeLabel)->toBeNull();
});

it('shows a ticket without a seat nothing when its registration\'s unbound places are not one row', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $ticket = attendeeTicket($brand, $event['eventId'], holder: ticketPerson(['display_name' => 'Tom Tisch']), typeName: 'Table');
    $type = (string) Str::ulid();

    // A "+1 table" extra and a seat in a row: not a row ticket's seat.
    attendeeSeatBook($brand, $event['eventId'], (string) $ticket->registration_id, null, 'T-1', $type, 'Table');
    attendeeSeatBook($brand, $event['eventId'], (string) $ticket->registration_id, null, 'A-05', $type, 'Seat', (string) Str::ulid(), 'Reihe 3');

    expect(app(TicketSeats::class)->for([$ticket]))->toBe([]);
});

it('says the wording on the ticket page, and the page of a ticket without a row has none', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $event = attendeeFixture($brand);
    $scene = rowTicketScene($brand, $event['eventId']);

    foreach ([[$scene['picker'], 'Reihe 3, place A-04'], [$scene['waiting'], 'Reihe 3 – place not chosen yet']] as [$admission, $wording]) {
        $holder = User::query()->findOrFail($admission->holder_user_id);

        $this->actingAs($holder)
            ->get('/my/tickets/'.$admission->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('seat.wording', $wording)
                ->where('seat.rowLabel', 'Reihe 3'));
        app()->forgetScopedInstances();
    }
});

it('prints the wording on the PDF page of each ticket', function (): void {
    $brand = $this->withBrand(ticketOperatorBrand());
    ticketSigningKey($brand);
    $event = attendeeFixture($brand);
    $scene = rowTicketScene($brand, $event['eventId']);

    // The pages as the document is handed them, before dompdf turns them into bytes.
    $pages = [];
    View::composer('admission::tickets.document', function ($view) use (&$pages): void {
        $pages = $view->getData()['pages'];
    });

    $pdf = app(TicketDocumentRenderer::class)->render(collect([$scene['picker'], $scene['waiting']]));

    expect(str_starts_with($pdf, '%PDF'))->toBeTrue();

    expect($pages)->toHaveCount(2)
        ->and($pages[0])->toContain('Seat: Reihe 3, place A-04')
        ->and($pages[1])->toContain('Seat: Reihe 3 – place not chosen yet');
});

it('words the attendee list\'s seat column: the seat in its row, the unpicked ticket\'s row alone', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $scene = rowTicketScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId']))
        ->assertOk()
        ->assertInertia(function (Assert $page) use ($scene): void {
            $rows = collect($page->toArray()['props']['attendees']['data'])->keyBy('admissionId');

            expect($rows[$scene['picker']->id]['seat'])->toBe('Reihe 3, place A-04')
                // Not "A-05, A-06": the row is what is true of this ticket.
                ->and($rows[$scene['waiting']->id]['seat'])->toBe('Reihe 3 – place not chosen yet');
        });
});

it('keeps the list of places for an unbound registration that is not a row', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $scene = attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], ['sort' => 'seat']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('attendees.data.0.seat', 'A-2')
            ->where('attendees.data.2.seat', 'B-1'));
});

it('shows the manager each ticket\'s wording in the registration\'s rows', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $scene = rowTicketScene($brand, $event['eventId']);
    $buyer = User::factory()->create();
    foreach ([$scene['picker'], $scene['waiting']] as $admission) {
        $admission->forceFill(['buyer_user_id' => $buyer->id])->save();
    }

    $this->actingAs($buyer);
    $manager = app(BuildTicketManager::class)->handle($scene['registrationId'], (string) $buyer->id);
    $byId = collect($manager?->admissions ?? [])->keyBy('id');

    expect($byId[$scene['picker']->id]->seat?->wording)->toBe('Reihe 3, place A-04')
        ->and($byId[$scene['waiting']->id]->seat?->wording)->toBe('Reihe 3 – place not chosen yet');
});

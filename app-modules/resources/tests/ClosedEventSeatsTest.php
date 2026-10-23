<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Models\Event as EventModel;
use Konventix\Identity\Models\User;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Actions\ExpireResourceHolds;
use Konventix\Resources\Actions\MoveRowClaim;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\ReservePlaceForOperator;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Actions\SwapRowSeats;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Listeners\ProjectEventWindow;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\BuildRowGroupForm;
use Konventix\Resources\Support\BuildSeatSummary;
use Konventix\Resources\Support\BuildTicketSeat;
use Konventix\Resources\Support\ClosedEventSeats;

/**
 * The seats of a closed event are locked for self-service (D-RES-15, ADR-0092,
 * #622). A closed event is one that is concluded, archived or cancelled: the
 * window projects the three facts (`concluded_at`, `archived_at`,
 * `cancelled_at`) and `isClosed()` reads them. The buyer's and the holder's
 * paths refuse with one sentence; the organiser's tools and the system paths
 * keep working, because that is how a closed event is corrected and how its
 * places still come back on a cancellation or a refund.
 *
 * Helpers prefixed `closedSeats*` (Pest helpers are process-global).
 */
const CLOSED_SEATS_HOW = ['concluded', 'archived', 'cancelled'];

/**
 * Closes the event through Event's real contract event, which Resources'
 * listeners hear.
 */
function closedSeatsClose(string $eventId, string $brandId, string $how): void
{
    $at = now()->toIso8601String();

    match ($how) {
        'concluded' => event(new EventConcluded($eventId, $brandId, $at)),
        'archived' => event(new EventArchived($eventId, $brandId, $at)),
        'cancelled' => event(new EventCancelled($eventId, $brandId, 'force-majeure', $at)),
    };
}

function closedSeatsWindow(string $eventId): ResourceEventWindow
{
    return ResourceEventWindow::withoutBrandScope()->where('event_id', $eventId)->firstOrFail();
}

/**
 * The refusal message of the first field that carries one.
 *
 * @param  array<string, list<string>>  $errors
 */
function closedSeatsOnly(array $errors, string $key): string
{
    expect(array_keys($errors))->toBe([$key]);

    return $errors[$key][0];
}

function closedSeatsLedger(): void
{
    app()->instance(SeatUnitLedger::class, new class implements SeatUnitLedger
    {
        public function adjust(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment
        {
            return SeatUnitAdjustment::applied(10, $seatUnits);
        }
    });
}

/**
 * A buyer with a claim for two seats, a published plan of three places and one
 * ticket held by the buyer who has already picked the first place — the state
 * a closed event is found in. Not yet closed.
 *
 * @return array{user: User, registrationId: string, eventId: string, claim: ResourceClaim, places: list<Konventix\Resources\Models\Resource>, window: ResourceEventWindow, admission: ResourceAdmission, booking: ResourceBooking}
 */
function closedSeatsScene(object $test, bool $picked = true): array
{
    $brand = $test->brand;
    $scene = seatPickScene($brand, places: 3, quantity: 2);
    $admission = seatingAdmission($scene['registrationId'], $scene['eventId'], (string) $scene['user']->getKey(), (string) $scene['user']->getKey());
    $booking = null;

    if ($picked) {
        $booking = app(AssignPlaceToAdmission::class)->handle($scene['claim'], $admission, $scene['places'][0]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $scene['user']->getKey());
    }

    return [...$scene, 'admission' => $admission, 'booking' => $booking];
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources', $this->brand);
});

/*
 * The projection.
 */

it('closes the window on EventConcluded, on EventArchived alone and on EventCancelled, and not before', function (string $how): void {
    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $this->brand->id);

    expect(closedSeatsWindow($eventId)->isClosed())->toBeFalse()
        ->and(ClosedEventSeats::isClosed($this->brand->id, $eventId))->toBeFalse();

    closedSeatsClose($eventId, $this->brand->id, $how);

    $window = closedSeatsWindow($eventId);

    expect($window->isClosed())->toBeTrue()
        ->and(ClosedEventSeats::isClosed($this->brand->id, $eventId))->toBeTrue()
        ->and($window->concluded_at !== null)->toBe($how === 'concluded')
        ->and($window->archived_at !== null)->toBe($how === 'archived')
        ->and($window->cancelled_at !== null)->toBe($how === 'cancelled');
})->with(CLOSED_SEATS_HOW);

it('keeps the first conclusion, stores the instant it names and creates no window of its own', function (): void {
    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $this->brand->id);
    $listener = app(ProjectEventWindow::class);

    $listener->handleConcluded(new EventConcluded($eventId, $this->brand->id, '2027-06-17T20:00:00+02:00'));
    $listener->handleConcluded(new EventConcluded($eventId, $this->brand->id, '2027-07-01T09:00:00+02:00'));

    expect(closedSeatsWindow($eventId)->concluded_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-06-17 18:00:00');

    $listener->handleConcluded(new EventConcluded($ghost = (string) Str::ulid(), $this->brand->id, now()->toIso8601String()));

    expect(ResourceEventWindow::withoutBrandScope()->where('event_id', $ghost)->exists())->toBeFalse();
});

it('is rebuilt by event:replay-details --with-state, whichever lifecycle event the current state fires', function (): void {
    $cases = [
        'concluded' => EventModel::factory()->concluded()->create(['name' => 'Concluded', 'slug' => 'concluded']),
        // Archived alone: the replay fires EventArchived only, never EventConcluded first.
        'archived' => EventModel::factory()->archived()->create(['name' => 'Archived', 'slug' => 'archived', 'concluded_at' => null]),
        'cancelled' => EventModel::factory()->cancelled()->create(['name' => 'Cancelled', 'slug' => 'cancelled']),
        'open' => EventModel::factory()->published()->create(['name' => 'Open', 'slug' => 'open']),
    ];

    foreach ($cases as $event) {
        expect(ResourceEventWindow::withoutBrandScope()->where('event_id', $event->id)->exists())->toBeFalse();
    }

    // Without the state the windows exist and are open.
    $this->artisan('event:replay-details')->assertSuccessful();

    foreach ($cases as $event) {
        expect(closedSeatsWindow($event->id)->isClosed())->toBeFalse();
    }

    $this->artisan('event:replay-details', ['--with-state' => true])->assertSuccessful();

    expect(closedSeatsWindow($cases['concluded']->id)->isClosed())->toBeTrue()
        ->and(closedSeatsWindow($cases['concluded']->id)->concluded_at)->not->toBeNull()
        ->and(closedSeatsWindow($cases['archived']->id)->isClosed())->toBeTrue()
        ->and(closedSeatsWindow($cases['archived']->id)->concluded_at)->toBeNull()
        ->and(closedSeatsWindow($cases['cancelled']->id)->isClosed())->toBeTrue()
        ->and(closedSeatsWindow($cases['open']->id)->isClosed())->toBeFalse();

    // And a second run changes nothing.
    $first = closedSeatsWindow($cases['concluded']->id)->concluded_at;
    $this->artisan('event:replay-details', ['--with-state' => true])->assertSuccessful();

    expect(closedSeatsWindow($cases['concluded']->id)->concluded_at->equalTo($first))->toBeTrue();
});

it('closes an imported past event that arrives concluded without a stored instant', function (): void {
    // The import creates the row in its final state; `concluded_at` may be unset.
    $event = EventModel::factory()->concluded()->create(['name' => 'Imported', 'slug' => 'imported', 'concluded_at' => null]);

    $this->artisan('event:replay-details', ['--with-state' => true])->assertSuccessful();

    expect(closedSeatsWindow($event->id)->isClosed())->toBeTrue();
});

it('leaves an imported upcoming event open until it concludes', function (): void {
    $event = EventModel::factory()->published()->create(['name' => 'Imported upcoming', 'slug' => 'imported-upcoming', 'ends_at' => now()->addMonth()]);

    $this->artisan('event:replay-details', ['--with-state' => true])->assertSuccessful();

    expect(closedSeatsWindow($event->id)->isClosed())->toBeFalse();

    event(new EventConcluded($event->id, $this->brand->id, now()->toIso8601String()));

    expect(closedSeatsWindow($event->id)->isClosed())->toBeTrue();
});

it('reads a past event that is still published as open: the lock follows the state, not the clock', function (): void {
    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $this->brand->id, startsAt: '2020-01-01 10:00:00', endsAt: '2020-01-02 18:00:00');

    expect(closedSeatsWindow($eventId)->hasStarted())->toBeTrue()
        ->and(closedSeatsWindow($eventId)->isClosed())->toBeFalse();
});

it('backfills the windows of events that were closed by their state before the column existed', function (): void {
    $concluded = EventModel::factory()->concluded()->create(['name' => 'Concluded', 'slug' => 'concluded-b', 'concluded_at' => null]);
    $archived = EventModel::factory()->archived()->create(['name' => 'Archived', 'slug' => 'archived-b', 'concluded_at' => null, 'archived_at' => null]);
    $cancelled = EventModel::factory()->cancelled()->create(['name' => 'Cancelled', 'slug' => 'cancelled-b', 'cancelled_at' => null]);
    $open = EventModel::factory()->published()->create(['name' => 'Open', 'slug' => 'open-b']);

    // Windows as the projection left them before this release: open.
    $this->artisan('event:replay-details')->assertSuccessful();

    $path = base_path('app-modules/resources/database/migrations/2026_11_04_622000_add_concluded_at_to_resource_event_windows_table.php');
    $migration = (fn (): object => $this->resolvePath($path))->call(app('migrator'));
    $migration->backfill();

    expect(closedSeatsWindow($concluded->id)->concluded_at)->not->toBeNull()
        ->and(closedSeatsWindow($archived->id)->archived_at)->not->toBeNull()
        ->and(closedSeatsWindow($cancelled->id)->cancelled_at)->not->toBeNull()
        ->and(closedSeatsWindow($open->id)->isClosed())->toBeFalse();

    // Idempotent: a second run moves nothing.
    $stored = closedSeatsWindow($concluded->id)->concluded_at;
    $migration->backfill();

    expect(closedSeatsWindow($concluded->id)->concluded_at->equalTo($stored))->toBeTrue();
});

/*
 * Buyer and holder paths are refused on a closed event.
 */

it('refuses the buyer\'s registration-level pick on a closed event and changes nothing', function (string $how): void {
    $scene = seatPickScene($this->brand, places: 2, quantity: 1);
    closedSeatsClose($scene['eventId'], $this->brand->id, $how);

    $errors = seatingRefusal(fn () => app(AssignPlacesToRegistration::class)->handle($scene['claim'], [$scene['places'][0]->id], AssignPlacesToRegistration::ACTOR_REGISTRANT, (string) $scene['user']->getKey()));

    expect(closedSeatsOnly($errors, 'placeIds'))->toBe(ClosedEventSeats::message())
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->count())->toBe(0)
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->state)->toBe(ClaimState::Unplaced);
})->with(CLOSED_SEATS_HOW);

it('refuses a ticket\'s pick, change and giving up on a closed event, in every way it is closed', function (string $how): void {
    $scene = closedSeatsScene($this);
    closedSeatsClose($scene['eventId'], $this->brand->id, $how);
    $userId = (string) $scene['user']->getKey();

    $change = seatingRefusal(fn () => app(AssignPlaceToAdmission::class)->handle($scene['claim'], $scene['admission'], $scene['places'][1]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $userId));
    $giveUp = seatingRefusal(fn () => app(AssignPlaceToAdmission::class)->handle($scene['claim'], $scene['admission'], null, AssignPlaceToAdmission::ACTOR_REGISTRANT, $userId));

    expect(closedSeatsOnly($change, 'placeIds'))->toBe(ClosedEventSeats::message())
        ->and(closedSeatsOnly($giveUp, 'placeIds'))->toBe(ClosedEventSeats::message())
        // The seat stays exactly where it was.
        ->and($scene['booking']->fresh()->state)->toBe(BookingState::Confirmed)
        ->and($scene['booking']->fresh()->resource_id)->toBe($scene['places'][0]->id)
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->state)->toBe(ClaimState::Placed);
})->with(CLOSED_SEATS_HOW);

it('refuses a holder\'s pick and unbind inside a row on a closed event', function (string $how): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    [$first] = $scene['admissions'];
    $claim = ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id);
    app(AssignPlaceToAdmission::class)->handle($claim, $first, $scene['places'][1]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $first->holder_user_id);
    $before = seatingRowBindings($scene['claim']->id);

    closedSeatsClose($scene['eventId'], $this->brand->id, $how);

    $pick = seatingRefusal(fn () => app(AssignPlaceToAdmission::class)->handle($claim, $first, $scene['places'][2]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $first->holder_user_id));
    $unbind = seatingRefusal(fn () => app(AssignPlaceToAdmission::class)->handle($claim, $first, null, AssignPlaceToAdmission::ACTOR_REGISTRANT, $first->holder_user_id));

    expect(closedSeatsOnly($pick, 'placeIds'))->toBe(ClosedEventSeats::message())
        ->and(closedSeatsOnly($unbind, 'placeIds'))->toBe(ClosedEventSeats::message())
        ->and(seatingRowBindings($scene['claim']->id))->toBe($before);
})->with(CLOSED_SEATS_HOW);

it('refuses the buyer\'s row switch on a closed event, even before the event has started, and the organiser still moves it', function (string $how): void {
    closedSeatsLedger();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, min: 4, max: 6);
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2', prefix: 'B');
    closedSeatsClose($scene['eventId'], $this->brand->id, $how);

    expect($scene['window']->fresh()->hasStarted())->toBeFalse();

    $errors = seatingRefusal(fn () => app(MoveRowClaim::class)->handle($scene['claim'], $target, MoveRowClaim::ACTOR_REGISTRANT, $scene['buyerId']));

    expect(closedSeatsOnly($errors, 'seatRowId'))->toBe(ClosedEventSeats::message())
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->seat_row_id)->toBe($scene['row']->id);

    $outcome = app(MoveRowClaim::class)->handle($scene['claim'], $target, MoveRowClaim::ACTOR_OPERATOR, (string) Str::ulid());

    expect($outcome->seatRowId)->toBe($target->id);
})->with(CLOSED_SEATS_HOW);

it('refuses the buyer\'s group name on a closed event, also before it would have started, and the organiser still sets it', function (string $how): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1);
    app(SetRowGroupName::class)->handle($scene['claim'], 'Clan Alpha', SetRowGroupName::ACTOR_REGISTRANT, $scene['buyerId']);
    closedSeatsClose($scene['eventId'], $this->brand->id, $how);

    $errors = seatingRefusal(fn () => app(SetRowGroupName::class)->handle($scene['claim'], 'Clan Beta', SetRowGroupName::ACTOR_REGISTRANT, $scene['buyerId']));

    expect(closedSeatsOnly($errors, 'groupName'))->toContain('This event is over')
        ->and($scene['claim']->fresh()->group_name)->toBe('Clan Alpha');

    app(SetRowGroupName::class)->handle($scene['claim'], 'Clan Gamma', SetRowGroupName::ACTOR_OPERATOR, (string) Str::ulid());

    expect($scene['claim']->fresh()->group_name)->toBe('Clan Gamma');
})->with(CLOSED_SEATS_HOW);

it('still lets the buyer and the holder change seats while the event is open, also long after it started', function (): void {
    $scene = closedSeatsScene($this);
    $userId = (string) $scene['user']->getKey();
    $this->travelTo($scene['window']->ends_at->addDays(3));

    expect(closedSeatsWindow($scene['eventId'])->isClosed())->toBeFalse();

    $moved = app(AssignPlaceToAdmission::class)->handle($scene['claim'], $scene['admission'], $scene['places'][1]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $userId);

    expect($moved?->resource_id)->toBe($scene['places'][1]->id);
});

it('answers the browser\'s posts with the sentence on the field the picker shows', function (): void {
    $scene = closedSeatsScene($this);
    $other = $scene['places'][1]->id;
    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');
    $this->actingAs($scene['user']);

    $this->post("/my/registrations/{$scene['registrationId']}/seat", ['placeIds' => [$other]])
        ->assertSessionHasErrors(['placeIds' => ClosedEventSeats::message()]);
    $this->post("/my/admissions/{$scene['admission']->id}/seat", ['placeIds' => [$other]])
        ->assertSessionHasErrors(['placeIds' => ClosedEventSeats::message()]);
    $this->delete("/my/admissions/{$scene['admission']->id}/seat")
        ->assertSessionHasErrors(['placeIds' => ClosedEventSeats::message()]);

    expect($scene['booking']->fresh()->resource_id)->toBe($scene['places'][0]->id);
});

it('answers the row switch and the group name posts of a closed event with the sentence', function (): void {
    closedSeatsLedger();
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, min: 4, max: 6, buyerId: (string) $buyer->getKey());
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2', prefix: 'B');
    closedSeatsClose($scene['eventId'], $this->brand->id, 'cancelled');
    $this->actingAs($buyer);

    $this->post("/my/registrations/{$scene['registrationId']}/row", ['seatRowId' => $target->id])
        ->assertSessionHasErrors(['seatRowId' => ClosedEventSeats::message()]);
    $this->put("/my/registrations/{$scene['registrationId']}/seat/group-name", ['groupName' => 'Late'])
        ->assertSessionHasErrors('groupName');
});

/*
 * The organiser's tools and the system paths keep working on a closed event.
 */

it('lets the organiser place, move, reserve, transfer, release and swap on a closed event', function (string $how): void {
    $scene = closedSeatsScene($this);
    $actor = (string) Str::ulid();
    closedSeatsClose($scene['eventId'], $this->brand->id, $how);

    // Registration-level and per-ticket placement, in the organiser's mode.
    $placed = app(AssignPlaceToAdmission::class)->handle($scene['claim'], $scene['admission'], $scene['places'][1]->id, AssignPlaceToAdmission::ACTOR_OPERATOR, $actor);
    expect($placed?->resource_id)->toBe($scene['places'][1]->id);

    $registrationLevel = app(AssignPlacesToRegistration::class)->handle($scene['claim'], [$scene['places'][0]->id, $scene['places'][2]->id], AssignPlacesToRegistration::ACTOR_OPERATOR, null);
    expect($registrationLevel)->toHaveCount(2);

    // Transfer one booking, reserve the freed place, release a seat.
    $booking = ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->whereIn('state', BookingState::occupyingValues())->orderBy('id')->firstOrFail();
    $free = $scene['places'][1];
    $transferred = app(TransferResourceBooking::class)->handle($booking, $free, $actor);
    expect($transferred->resource_id)->toBe($free->id);

    $reserved = app(ReservePlaceForOperator::class)->handle($scene['places'][$booking->resource_id === $scene['places'][0]->id ? 0 : 2], $actor);
    expect($reserved->state)->toBe(BookingState::Confirmed);

    app(ReleaseSeatForOperator::class)->handle($transferred->fresh(), $actor);
    expect($transferred->fresh()->state)->toBe(BookingState::Released);
})->with(CLOSED_SEATS_HOW);

it('lets the organiser swap two holders of a row on a closed event', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    [$first, $second] = $scene['admissions'];
    $claim = ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id);
    app(AssignPlaceToAdmission::class)->handle($claim, $first, $scene['places'][0]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $first->holder_user_id);
    app(AssignPlaceToAdmission::class)->handle($claim, $second, $scene['places'][2]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $second->holder_user_id);
    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');

    app(SwapRowSeats::class)->handle($claim, $first->id, $second->id, (string) Str::ulid());

    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => $second->id, 'A-02' => null, 'A-03' => $first->id, 'A-04' => null]);
});

it('lets the organiser\'s console route place a seat on a closed event', function (): void {
    $scene = closedSeatsScene($this, picked: false);
    closedSeatsClose($scene['eventId'], $this->brand->id, 'archived');
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf']);

    $this->actingAs($admin)
        ->post("http://admin.seating.test/admin/seating/claims/{$scene['claim']->id}/place", ['assignments' => [['placeId' => $scene['places'][0]->id, 'admissionId' => $scene['admission']->id]]])
        ->assertSessionHasNoErrors();

    expect(ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->whereIn('state', BookingState::occupyingValues())->value('resource_id'))->toBe($scene['places'][0]->id);
});

it('frees the places of a registration cancelled after the event closed', function (): void {
    $scene = closedSeatsScene($this);
    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');

    seatingCancelRegistration($scene['registrationId']);

    expect($scene['booking']->fresh()->state)->toBe(BookingState::Cancelled);
});

it('frees the places of a registration rejected or refunded after the event was cancelled', function (): void {
    $scene = closedSeatsScene($this);
    closedSeatsClose($scene['eventId'], $this->brand->id, 'cancelled');

    seatingRejectRegistration($scene['registrationId']);

    expect($scene['booking']->fresh()->state)->toBe(BookingState::Cancelled);
});

it('unbinds the seat of a revoked ticket of a row on a closed event, and keeps the row whole', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1);
    $claim = ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id);
    app(AssignPlaceToAdmission::class)->handle($claim, $scene['admissions'][0], $scene['places'][1]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $scene['admissions'][0]->holder_user_id);
    closedSeatsClose($scene['eventId'], $this->brand->id, 'archived');

    event(new AdmissionRevoked(
        admissionId: $scene['admissions'][0]->id,
        registrationId: $scene['registrationId'],
        eventId: $scene['eventId'],
        brandId: $this->brand->id,
        revokedByUserId: null,
        reasonCode: 'refund',
        revokedAt: now()->toIso8601String(),
    ));

    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => null, 'A-02' => null, 'A-03' => null]);
});

it('still expires the holds of a closed event', function (): void {
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $this->brand->id);
    $type = seatingUnitType($eventId);
    $lapsed = seatingHold(seatingPublishedResource($type, 'A-01'), $window);
    closedSeatsClose($eventId, $this->brand->id, 'cancelled');

    $this->travelTo(now()->addMinutes(31));

    expect(app(ExpireResourceHolds::class)->handle())->toBe(1)
        ->and($lapsed->fresh()->state)->toBe(BookingState::Expired);
});

/*
 * What the participant's pages say.
 */

it('hands the picker a read-only plan with the flag set on a closed event, and not on an open one', function (): void {
    $scene = closedSeatsScene($this);
    $this->actingAs($scene['user']);

    $this->get("/my/registrations/{$scene['registrationId']}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('seating/Pick')->where('eventClosed', false));

    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');

    $this->get("/my/registrations/{$scene['registrationId']}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('seating/Pick')
            ->where('eventClosed', true)
            // The plan and the viewer's own seat are still on show.
            ->has('plans', 1)
            ->where('availability.places.'.$scene['places'][0]->id, 'mine'));

    $this->get("/my/admissions/{$scene['admission']->id}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('seating/Pick')
            ->where('eventClosed', true)
            ->where('admissionId', $scene['admission']->id)
            ->where('currentPlaceIds', [$scene['places'][0]->id]));
});

it('says on the row switch page why the row cannot be changed on a closed event', function (): void {
    closedSeatsLedger();
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, min: 4, max: 6, buyerId: (string) $buyer->getKey());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2', prefix: 'B');
    $this->actingAs($buyer);

    $this->get("/my/registrations/{$scene['registrationId']}/seat")
        ->assertInertia(fn (AssertableInertia $page) => $page->component('seating/RowSwitch')->where('mayChange', true)->has('targets', 1));

    closedSeatsClose($scene['eventId'], $this->brand->id, 'archived');

    $this->get("/my/registrations/{$scene['registrationId']}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('seating/RowSwitch')
            ->where('mayChange', false)
            ->where('refusal', ClosedEventSeats::message())
            ->where('targets', []));
});

it('takes the seat actions out of "Meine Registrierung" and the ticket page on a closed event', function (): void {
    $scene = closedSeatsScene($this);
    $this->actingAs($scene['user']);

    expect(app(BuildSeatSummary::class)->handle($scene['registrationId'])?->eventClosed)->toBeFalse()
        ->and(app(BuildTicketSeat::class)->handle($scene['admission']->id)?->eventClosed)->toBeFalse();

    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');

    $summary = app(BuildSeatSummary::class)->handle($scene['registrationId']);
    $ticket = app(BuildTicketSeat::class)->handle($scene['admission']->id);

    expect($summary?->eventClosed)->toBeTrue()
        ->and($summary->admissions[0]->placeRef)->not->toBeNull()
        ->and($summary->noFreePlaces)->toBeFalse()
        ->and($ticket?->eventClosed)->toBeTrue()
        ->and($ticket->placeLabel)->not->toBeNull()
        ->and($ticket->noFreePlaces)->toBeFalse();
});

it('does not offer a "category full" note on a closed event, where nobody can choose any more', function (): void {
    $scene = seatPickScene($this->brand, places: 1, quantity: 1);
    // The only place is taken by somebody else.
    seatingBooking($scene['places'][0], $scene['window'], (string) Str::ulid());
    $this->actingAs($scene['user']);

    expect(app(BuildSeatSummary::class)->handle($scene['registrationId'])?->noFreePlaces)->toBeTrue();

    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');

    expect(app(BuildSeatSummary::class)->handle($scene['registrationId'])?->noFreePlaces)->toBeFalse();
});

it('takes "Change row" off the row card and the group name field off the page of a closed event', function (): void {
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, buyerId: (string) $buyer->getKey());
    $this->actingAs($buyer);

    expect(app(BuildSeatSummary::class)->handle($scene['registrationId'])?->row?->mayChange)->toBeTrue()
        ->and(app(BuildRowGroupForm::class)->handle($scene['registrationId'])?->canEdit)->toBeTrue();

    closedSeatsClose($scene['eventId'], $this->brand->id, 'cancelled');

    expect(app(BuildSeatSummary::class)->handle($scene['registrationId'])?->row?->mayChange)->toBeFalse()
        ->and(app(BuildRowGroupForm::class)->handle($scene['registrationId'])?->canEdit)->toBeFalse();
});

it('gives the viewer no picker link on the public plan of a closed event, and leaves their seats on it', function (): void {
    $scene = seatplanBlockScene($this->brand, places: 3);
    $buyer = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($scene['eventId'], $registrationId, (string) $buyer->getKey(), [$scene['type']->id], 1);
    $ticket = seatingAdmission($registrationId, $scene['eventId'], (string) $buyer->getKey(), (string) $buyer->getKey());
    seatingBooking($scene['places'][0], seatingWindow($scene['eventId'], $this->brand->id), $registrationId, $claim);
    $url = '/my/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id;

    $this->actingAs($buyer)->getJson($url)->assertOk()->assertJsonPath('pickerUrl', '/my/admissions/'.$ticket->id.'/seat');

    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');

    $this->actingAs($buyer)->getJson($url)
        ->assertOk()
        ->assertJsonPath('pickerUrl', null)
        ->assertJsonPath('placeIds', [$scene['places'][0]->getKey()]);
});

it('does not change what the public seat plan serves for a closed event', function (): void {
    $scene = seatplanBlockScene($this->brand, places: 3);
    $plan = '/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id;
    $occupancy = $plan.'/occupancy';

    $planBefore = $this->getJson($plan)->assertOk();
    $occupancyBefore = $this->getJson($occupancy)->assertOk();

    closedSeatsClose($scene['eventId'], $this->brand->id, 'concluded');

    // Concluding is not archiving: the listing rule (`archived_at`) is untouched.
    $this->getJson($plan)->assertOk()->assertExactJson($planBefore->json());
    $this->getJson($occupancy)->assertOk()->assertExactJson($occupancyBefore->json());
});

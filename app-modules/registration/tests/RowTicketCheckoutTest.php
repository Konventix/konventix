<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Actions\RejectRegistration;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Stats\PublicTicketStats;
use Konventix\Resources\Actions\ExpireResourceHolds;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;

/**
 * A row ticket's checkout (#612, ADR-0090 point 4, design §5.3, §6): the
 * submission takes the smallest fitting empty row through Platform's
 * `RowSeating` (Resources' real binding), stores its seats as
 * `quota_units` and consumes them on every quota last; no row, or no quota
 * room for its seats, is the sold-out form error with nothing written; the
 * deferred, approval and cancellation paths keep or free the whole row and
 * exactly its units; the form and the ticket-stats read sold out without a
 * row.
 *
 * Helpers prefixed `rowCheckout*` (Pest helpers are process-global).
 *
 * @return array{type: RegistrationType, category: ResourceType, plan: Plan, quota: Quota, event: Quota}
 */
function rowCheckoutScene(Brand $brand, RegistrationSettlement $settlement = RegistrationSettlement::Free, ConfirmationGate $gate = ConfirmationGate::OnSubmit, bool $approval = false, int $quota = 40): array
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $category = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);

    $factory = RegistrationType::factory()
        ->rowTicket(admissions: 6, min: 6, max: 10, categoryIds: [$category->id])
        ->settlement($settlement)
        ->confirmationGate($gate);

    if ($settlement !== RegistrationSettlement::Free) {
        $factory = $factory->priced();
    }

    if ($approval) {
        $factory = $factory->requiringApproval();
    }

    $type = $factory->create(['event_id' => $eventId, 'name' => 'Clan row']);
    $seats = Quota::factory()->withCapacity($quota)->create(['name' => 'Hall seats']);
    $event = Quota::factory()->withCapacity(300)->create(['name' => 'Event']);
    $type->quotas()->attach([$seats->id, $event->id]);

    return ['type' => $type, 'category' => $category, 'plan' => $plan, 'quota' => $seats, 'event' => $event];
}

function rowCheckoutSubmit(RegistrationType $type, ?string $userId = null): Registration
{
    return app(SubmitRegistration::class)->handle($type, $userId ?? (string) User::factory()->create()->getKey(), new SubmitRegistrationData(
        organizationName: null,
        billingRecipientName: 'Ada Lovelace',
        billingEmail: 'ada@example.test',
    ));
}

function rowCheckoutClaim(Registration $registration): ResourceClaim
{
    return ResourceClaim::withoutBrandScope()->where('registration_id', $registration->id)->sole();
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
});

it('takes the smallest fitting empty row of a free row ticket, confirms it in the submission and consumes its seats', function (): void {
    $scene = rowCheckoutScene($this->brand);
    seatingRowOfPlaces($scene['plan'], $scene['category'], 10, 'Reihe 1');
    $row = seatingRowOfPlaces($scene['plan'], $scene['category'], 8, 'Reihe 2');

    $registration = rowCheckoutSubmit($scene['type']);
    $claim = rowCheckoutClaim($registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->fresh()->quotaUnits())->toBe(8)
        ->and($scene['quota']->fresh()->consumed)->toBe(8)
        ->and($scene['event']->fresh()->consumed)->toBe(8)
        ->and($claim->seat_row_id)->toBe($row['row']->id)
        ->and($claim->state)->toBe(ClaimState::Placed)
        ->and(seatingClaimBookings($claim->id)->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed && $booking->hold_expires_at === null))->toBeTrue()
        ->and(seatingClaimBookings($claim->id))->toHaveCount(8);
});

it('holds the row of a paid row ticket on the clock until the payment', function (): void {
    $scene = rowCheckoutScene($this->brand, RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    seatingRowOfPlaces($scene['plan'], $scene['category'], 7, 'Reihe 1');

    $registration = rowCheckoutSubmit($scene['type']);
    $bookings = seatingClaimBookings(rowCheckoutClaim($registration)->id);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted)
        ->and($registration->fresh()->quotaUnits())->toBe(7)
        ->and($scene['quota']->fresh()->consumed)->toBe(7)
        ->and($bookings)->toHaveCount(7)
        ->and($bookings->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Held && $booking->hold_expires_at !== null))->toBeTrue();
});

it('refuses a row ticket with no fitting empty row and writes nothing', function (): void {
    $scene = rowCheckoutScene($this->brand);
    $full = seatingRowOfPlaces($scene['plan'], $scene['category'], 8, 'Reihe 1');
    seatingOccupy($full['places'][0]);
    seatingRowOfPlaces($scene['plan'], $scene['category'], 12, 'Reihe 2');

    $errors = seatingRefusal(fn () => rowCheckoutSubmit($scene['type']));

    expect($errors)->toBe(['quantity' => ['No row for this ticket is free any more.']])
        ->and(Registration::query()->count())->toBe(0)
        ->and($scene['quota']->fresh()->consumed)->toBe(0)
        ->and(ResourceClaim::withoutBrandScope()->whereNotNull('row_seats_min')->count())->toBe(0);
});

it('refuses a row ticket whose seats the quota cannot take, with the row free again', function (): void {
    $scene = rowCheckoutScene($this->brand, quota: 9);
    $row = seatingRowOfPlaces($scene['plan'], $scene['category'], 10, 'Reihe 1');

    $errors = seatingRefusal(fn () => rowCheckoutSubmit($scene['type']));

    expect($errors)->toBe(['quantity' => ['No row for this ticket is free any more.']])
        ->and(Registration::query()->count())->toBe(0)
        ->and($scene['quota']->fresh()->consumed)->toBe(0)
        ->and(ResourceBooking::withoutBrandScope()->whereIn('resource_id', collect($row['places'])->pluck('id'))->count())->toBe(0);
});

it('holds the row of an approval type without a clock and gives every place and unit back on rejection', function (): void {
    $scene = rowCheckoutScene($this->brand, RegistrationSettlement::Free, ConfirmationGate::OnApproval, approval: true);
    $row = seatingRowOfPlaces($scene['plan'], $scene['category'], 6, 'Reihe 1');

    $registration = rowCheckoutSubmit($scene['type']);
    $claim = rowCheckoutClaim($registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted)
        ->and($scene['quota']->fresh()->consumed)->toBe(6)
        ->and(seatingClaimBookings($claim->id)->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Held && $booking->hold_expires_at === null))->toBeTrue();

    app(RejectRegistration::class)->handle($registration->fresh(), (string) Str::ulid(), 'no-room');

    expect($scene['quota']->fresh()->consumed)->toBe(0)
        ->and($scene['event']->fresh()->consumed)->toBe(0)
        ->and(seatingClaimBookings($claim->id))->toHaveCount(0)
        ->and(ResourceBooking::withoutBrandScope()->whereIn('resource_id', collect($row['places'])->pluck('id'))->whereIn('state', BookingState::occupyingValues())->count())->toBe(0);
});

it('keeps the row of a bank transfer confirmed until the operator cancels the unpaid order, then frees every place and unit', function (): void {
    $scene = rowCheckoutScene($this->brand, RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    seatingRowOfPlaces($scene['plan'], $scene['category'], 9, 'Reihe 1');
    $registration = rowCheckoutSubmit($scene['type']);
    $claim = rowCheckoutClaim($registration);

    event(new OrderSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $this->brand->id,
        settlesType: 'registration',
        settlesId: $registration->id,
        provider: 'bank_transfer',
        settlementAccountId: (string) Str::ulid(),
        dueOn: now()->addDays(7)->toDateString(),
    ));

    expect($registration->fresh()->settlement_deferred_via)->toBe('bank_transfer')
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Submitted)
        ->and(seatingClaimBookings($claim->id)->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed && $booking->hold_expires_at === null))->toBeTrue()
        ->and($claim->fresh()->confirmed_at)->not->toBeNull();

    event(new OrderCancelled(
        orderId: (string) Str::ulid(),
        brandId: $this->brand->id,
        settlesType: 'registration',
        settlesId: $registration->id,
        cancelledByUserId: (string) Str::ulid(),
        reasonCode: 'cancelled_unpaid',
        creditNoteId: null,
        cancelledAt: now()->toIso8601String(),
    ));

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($scene['quota']->fresh()->consumed)->toBe(0)
        ->and($scene['event']->fresh()->consumed)->toBe(0)
        ->and(seatingClaimBookings($claim->id))->toHaveCount(0)
        ->and($claim->fresh()->state)->toBe(ClaimState::Released);
});

it('keeps the row of an invoice chosen at checkout without a clock from placement (#619)', function (): void {
    // A type that lets the buyer choose card or invoice is an `instant` type:
    // its row is held on the clock until the checkout settles the route.
    $scene = rowCheckoutScene($this->brand, RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    seatingRowOfPlaces($scene['plan'], $scene['category'], 8, 'Reihe 1');
    $registration = rowCheckoutSubmit($scene['type']);
    $claim = rowCheckoutClaim($registration);

    expect(seatingClaimBookings($claim->id)->every(fn (ResourceBooking $booking): bool => $booking->hold_expires_at !== null))->toBeTrue();

    // ADR-0091 point 2: the invoice is a deferred route without an account.
    event(new OrderLineSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $this->brand->id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        provider: 'invoice',
        settlementAccountId: null,
        dueOn: now()->addDays(14)->toDateString(),
    ));

    expect($registration->fresh()->settlement_deferred_via)->toBe('invoice')
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Submitted)
        ->and(seatingClaimBookings($claim->id))->toHaveCount(8)
        ->and(seatingClaimBookings($claim->id)->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed && $booking->hold_expires_at === null))->toBeTrue()
        ->and($scene['quota']->fresh()->consumed)->toBe(8);

    // Long past the row-hold clock, the hold sweep leaves it alone.
    $this->travel(2)->hours();
    app(ExpireResourceHolds::class)->handle();

    expect(seatingClaimBookings($claim->id)->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed))->toBeTrue()
        ->and($claim->fresh()->state)->toBe(ClaimState::Placed);
});

it('reads sold out on the form and the ticket-stats while no fitting empty row is left', function (): void {
    $scene = rowCheckoutScene($this->brand);
    $only = seatingRowOfPlaces($scene['plan'], $scene['category'], 6, 'Reihe 1');
    $user = User::factory()->create();
    $type = $scene['type'];

    $this->actingAs($user)->get("/events/{$type->event_id}/register/{$type->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('rowSoldOut', false));

    seatingOccupy($only['places'][3]);

    $this->actingAs($user)->get("/events/{$type->event_id}/register/{$type->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('rowSoldOut', true));

    $stats = app(PublicTicketStats::class);
    $rows = $stats->rows($stats->snapshot($this->brand->id, $type->event_id), [$type->id], true, 5, true);

    expect($rows[0]->state->value)->toBe('sold-out');
});

it('answers a deadlock while the row is held with "try again" and nothing written', function (): void {
    $scene = rowCheckoutScene($this->brand);
    seatingRowOfPlaces($scene['plan'], $scene['category'], 6, 'Reihe 1');
    $type = $scene['type'];

    // A staged deadlock with PostgreSQL's own message (design §6.3): the
    // database aborted the submission while its row was being held.
    ResourceBooking::creating(function (): void {
        throw new QueryException('pgsql', 'insert into "resource_bookings"', [], new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'));
    });

    $this->actingAs(User::factory()->create())
        ->from("/events/{$type->event_id}/register/{$type->id}")
        ->post("/events/{$type->event_id}/register/{$type->id}", [
            'organizationName' => null,
            'billingRecipientName' => 'Ada Lovelace',
            'billingEmail' => 'ada@example.test',
        ])
        ->assertRedirect("/events/{$type->event_id}/register/{$type->id}")
        ->assertSessionHasErrors(['quantity' => 'The row could not be reserved — please try again.']);

    // Nothing to assert about the rows: Laravel returns to no savepoint on a
    // deadlock because PostgreSQL has already aborted the whole transaction
    // — a staged one leaves them inside the test's own transaction. The
    // probe (`SeatRaceProbeTest`) races real processes.
});

it('lets a deadlock of an ordinary ticket through as the failure it is', function (): void {
    $type = RegistrationType::factory()->create();
    $thrown = null;

    Registration::creating(function (): void {
        throw new QueryException('pgsql', 'insert into "registrations"', [], new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'));
    });

    $this->withoutExceptionHandling();

    try {
        $this->actingAs(User::factory()->create())->post("/events/{$type->event_id}/register/{$type->id}", [
            'organizationName' => null,
            'billingRecipientName' => 'Ada Lovelace',
            'billingEmail' => 'ada@example.test',
        ]);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown)->not->toBeInstanceOf(ValidationException::class);
});

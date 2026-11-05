<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Identity\Models\User;
use Konventix\Registration\Actions\AmendRegistration;
use Konventix\Registration\Actions\CancelRegistration;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Actions\ReduceRegistrationQuantity;
use Konventix\Registration\Actions\RejectRegistration;
use Konventix\Registration\Attendees\PublicAttendees;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Events\QuotaReleased;
use Konventix\Registration\Exceptions\IllegalRegistrationStateTransitionException;
use Konventix\Registration\Exceptions\RowTicketIndivisibleException;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationQuantityReduction;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Konventix\Registration\Stats\PublicTicketStats;

/**
 * Seat units (#611, ADR-0090, row tickets design §5.3–§5.5; D-REG-28,
 * D-REG-30): a row ticket holds its row's seats on every quota of its type
 * (`registrations.quota_units`, null meaning `quantity`), every release path
 * gives back exactly that once, it never waitlists, it is never reduced or
 * amended, and the capacity figures count seats while the public attendee
 * count stays registrants.
 *
 * The row itself is taken at checkout by #612 (`RowSeating::holdRow()`);
 * here a fixture stands for it: a registration with `quota_units` and the
 * same units consumed on its quotas, as the submission will leave them.
 *
 * Helpers prefixed `rowUnits`: Pest helpers are process-global
 * (.ai/rules/tests.md); used by this file only.
 *
 * @return array{0: RegistrationType, 1: Quota, 2: Quota}
 */
function rowUnitsType(int $categoryCapacity = 40, int $eventCapacity = 300): array
{
    $category = Quota::factory()->withCapacity($categoryCapacity)->create(['name' => 'Hall seats']);
    $event = Quota::factory()->withCapacity($eventCapacity)->create(['name' => 'Event']);

    $type = RegistrationType::factory()->rowTicket()->create(['name' => 'Clan row']);
    $type->quotas()->attach([$category->id, $event->id]);

    return [$type, $category, $event];
}

/**
 * A row registration holding `$seats` units on every quota of its type —
 * what the submission leaves once the row is held (#612).
 *
 * @param  array<string, mixed>  $attributes
 */
function rowUnitsRegistration(RegistrationType $type, int $seats = 10, array $attributes = []): Registration
{
    $registration = Registration::factory()->forType($type)->quotaUnits($seats)->create($attributes);

    foreach ($type->quotas()->get() as $quota) {
        $quota->consume($seats);
    }

    return $registration;
}

it('reads the quota units as the quantity unless a row set them', function (): void {
    $this->withBrand();

    expect(Registration::factory()->quantity(3)->create()->quotaUnits())->toBe(3)
        ->and(Registration::factory()->quotaUnits(10)->create()->quotaUnits())->toBe(10)
        ->and(Registration::factory()->make()->quota_units)->toBeNull();
});

it('gives a cancelled row ticket its seats back on every quota, exactly once', function (): void {
    $this->withBrand();
    [$type, $category, $event] = rowUnitsType();
    $registration = rowUnitsRegistration($type, 10, ['status' => RegistrationStatus::Confirmed]);

    expect($category->fresh()->consumed)->toBe(10)
        ->and($event->fresh()->consumed)->toBe(10);

    Event::fake([QuotaReleased::class]);

    app(CancelRegistration::class)->handle($registration, (string) Str::ulid(), 'registrant-withdrew');

    expect($category->fresh()->consumed)->toBe(0)
        ->and($event->fresh()->consumed)->toBe(0);

    Event::assertDispatched(QuotaReleased::class, fn (QuotaReleased $released): bool => $released->quotaId === $category->id && $released->releasedUnits === 10);
    Event::assertDispatched(QuotaReleased::class, fn (QuotaReleased $released): bool => $released->quotaId === $event->id && $released->releasedUnits === 10);

    // A second cancellation is refused before it touches a quota.
    $other = rowUnitsRegistration($type, 8, ['status' => RegistrationStatus::Confirmed]);

    expect(fn () => app(CancelRegistration::class)->handle($registration->fresh(), (string) Str::ulid(), 'again'))
        ->toThrow(IllegalRegistrationStateTransitionException::class)
        ->and($category->fresh()->consumed)->toBe(8)
        ->and($other->fresh()->quotaUnits())->toBe(8);
});

it('gives a rejected row application its seats back', function (): void {
    $this->withBrand();
    [$type, $category, $event] = rowUnitsType();
    $type->forceFill(['approval' => 'required', 'confirmation_gate' => 'on_approval'])->save();
    $registration = rowUnitsRegistration($type, 10);

    app(RejectRegistration::class)->handle($registration, (string) Str::ulid(), 'no-room');

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Rejected)
        ->and($category->fresh()->consumed)->toBe(0)
        ->and($event->fresh()->consumed)->toBe(0);
});

it('gives the seats back when the cart line of a pending row ticket expires', function (): void {
    $brand = $this->withBrand();
    [$type, $category] = rowUnitsType();
    $registration = rowUnitsRegistration($type, 10, ['payment_status' => PaymentStatus::Pending]);

    event(new CartLineExpired(
        cartId: (string) Str::ulid(),
        brandId: $brand->id,
        kind: 'registration',
        refId: $registration->id,
        requestKey: $registration->id,
        expiredAt: now()->toIso8601String(),
    ));

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($category->fresh()->consumed)->toBe(0);
});

it('gives the seats back when an organiser cancels the unpaid order of a row ticket not yet confirmed', function (): void {
    $brand = $this->withBrand();
    [$type, $category] = rowUnitsType();
    $registration = rowUnitsRegistration($type, 10, ['payment_status' => PaymentStatus::Pending]);

    event(new OrderCancelled(
        orderId: (string) Str::ulid(),
        brandId: $brand->id,
        settlesType: 'registration',
        settlesId: $registration->id,
        cancelledByUserId: (string) Str::ulid(),
        reasonCode: 'cancelled_unpaid',
        creditNoteId: null,
        cancelledAt: now()->toIso8601String(),
    ));

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($category->fresh()->consumed)->toBe(0);
});

it('still gives back the quantity of a registration without quota units', function (): void {
    $this->withBrand();
    $quota = Quota::factory()->withCapacity(10)->consumed(3)->create();
    $type = RegistrationType::factory()->maxQuantityPerRegistration(5)->create();
    $type->quotas()->attach($quota);
    $registration = Registration::factory()->forType($type)->quantity(3)->confirmed()->create();

    app(CancelRegistration::class)->handle($registration, null, 'registrant-withdrew');

    expect($quota->fresh()->consumed)->toBe(0);
});

it('never waitlists a sold-out row ticket', function (): void {
    $this->withBrand();
    [$type] = rowUnitsType(categoryCapacity: 0);

    try {
        app(JoinWaitlist::class)->handle($type, (string) Str::ulid(), new SubmitRegistrationData(organizationName: null, billingRecipientName: 'Ada', billingEmail: null));
        $this->fail('Expected the row ticket to refuse the waitlist.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('quantity');
    }

    expect(WaitlistEntry::query()->count())->toBe(0);
});

it('answers a sold-out row ticket on the form instead of queueing it', function (): void {
    $this->withBrand();
    [$type] = rowUnitsType(categoryCapacity: 0);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from("/events/{$type->event_id}/register/{$type->id}")
        ->post("/events/{$type->event_id}/register/{$type->id}", ['billingRecipientName' => 'Ada Lovelace'])
        ->assertSessionHasErrors('quantity');

    expect(WaitlistEntry::query()->count())->toBe(0)
        ->and(Registration::query()->count())->toBe(0);
});

it('refuses to reduce a row ticket, which is cancelled whole', function (): void {
    $this->withBrand();
    [$type, $category] = rowUnitsType();
    $registration = rowUnitsRegistration($type, 10, ['status' => RegistrationStatus::Confirmed]);

    try {
        app(ReduceRegistrationQuantity::class)->handle($registration, 1, 'goodwill');
        $this->fail('Expected the reduction to be refused.');
    } catch (RowTicketIndivisibleException $exception) {
        expect($exception->reason())->toBe('row_ticket_indivisible');
    }

    expect($registration->fresh()->quantity)->toBe(1)
        ->and($category->fresh()->consumed)->toBe(10)
        ->and(RegistrationQuantityReduction::query()->count())->toBe(0);
});

it('refuses to amend a row ticket', function (): void {
    $this->withBrand();
    [$type, $category] = rowUnitsType();
    $registration = rowUnitsRegistration($type, 10, ['status' => RegistrationStatus::Confirmed]);

    expect(fn () => app(AmendRegistration::class)->handle(
        registration: $registration,
        grants: [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)],
    ))->toThrow(RowTicketIndivisibleException::class)
        ->and($category->fresh()->consumed)->toBe(10);
});

it('refuses an amendment that would add a row', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create();

    try {
        app(AmendRegistration::class)->handle(
            registration: $registration,
            grants: [new GrantData(kind: GrantKind::Seating, role: 'row', quantity: 1, resourceTypeIds: [(string) Str::ulid()], seatingMode: SeatingMode::Pick, rowSeatsMin: 6, rowSeatsMax: 10)],
        );
        $this->fail('Expected the amendment to be refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('grants.0.rowSeatsMin');
    }
});

it('counts a row ticket in seats on the ticket-stats block', function (): void {
    $brand = $this->withBrand();
    [$type, $category] = rowUnitsType(categoryCapacity: 40, eventCapacity: 40);
    $type->quotas()->detach();
    $type->quotas()->attach($category);
    rowUnitsRegistration($type, 10, ['status' => RegistrationStatus::Confirmed]);
    rowUnitsRegistration($type, 8);

    $snapshot = app(PublicTicketStats::class)->snapshot($brand->id, $type->event_id);
    $row = app(PublicTicketStats::class)->rows($snapshot, [$type->id], false, 0, true)[0];

    // Sold and available are seats; the total is the whole quota, since
    // every consumed unit has a registration behind it.
    expect($row->sold)->toBe(18)
        ->and($row->available)->toBe(22)
        ->and($row->total)->toBe(40);
});

it('counts a row ticket by its live tickets, not by its one purchase (#682)', function (): void {
    $brand = $this->withBrand();
    [$type] = rowUnitsType();
    EventSummary::query()->create([
        'event_id' => $type->event_id,
        'name' => 'Wintercon',
        'slug' => 'wintercon',
        'visibility' => EventSummary::VISIBILITY_PUBLIC,
        'public_since' => now()->subWeek(),
    ]);

    // Admission issues one ticket per seat of the row; none has a holder yet.
    $row = rowUnitsRegistration($type, 10, ['status' => RegistrationStatus::Confirmed]);
    foreach (range(1, 10) as $ignored) {
        registrationHeldTicket($row, holderUserId: false);
    }
    registrationHeldTicket(Registration::factory()->forType(RegistrationType::factory()->forEvent($type->event_id)->create())->confirmed()->create());

    expect(PublicAttendees::count($type->event_id))->toBe(11);
});

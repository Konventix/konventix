<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Registration\Actions\CancelRegistration;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Events\QuotaExhausted;
use Konventix\Registration\Events\QuotaReleased;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Seating\RegistrationSeatUnitLedger;

/**
 * Registration's binding of `Platform\Seating\SeatUnitLedger` (#611,
 * ADR-0090, row tickets design §5.3): a row claim that changes size moves
 * the registration's quota units — growth consumes on every quota of the
 * type, shrinking releases with `QuotaReleased`, a growth no quota can take
 * changes nothing, the same change applied twice acts once.
 *
 * Helpers prefixed `seatLedger`: Pest helpers are process-global
 * (.ai/rules/tests.md); used by this file only.
 *
 * @return array{0: Registration, 1: Quota, 2: Quota}
 */
function seatLedgerRow(int $seats = 10, int $categoryCapacity = 40, int $eventCapacity = 300): array
{
    $category = Quota::factory()->withCapacity($categoryCapacity)->consumed($seats)->create();
    $event = Quota::factory()->withCapacity($eventCapacity)->consumed($seats)->create();

    $type = RegistrationType::factory()->rowTicket()->create();
    $type->quotas()->attach([$category->id, $event->id]);

    $registration = Registration::factory()->forType($type)->quotaUnits($seats)->confirmed()->create();

    return [$registration, $category, $event];
}

function seatLedger(): SeatUnitLedger
{
    return app(SeatUnitLedger::class);
}

it('is bound by Registration', function (): void {
    expect(seatLedger())->toBeInstanceOf(RegistrationSeatUnitLedger::class);
});

it('consumes the growth on every quota of the type', function (): void {
    $brand = $this->withBrand();
    [$registration, $category, $event] = seatLedgerRow(10);

    $result = seatLedger()->adjust($brand->id, $registration->id, 12, (string) Str::ulid());

    expect($result->ok)->toBeTrue()
        ->and($result->previousUnits)->toBe(10)
        ->and($result->seatUnits)->toBe(12)
        ->and($result->replayed)->toBeFalse()
        ->and($registration->fresh()->quota_units)->toBe(12)
        ->and($category->fresh()->consumed)->toBe(12)
        ->and($event->fresh()->consumed)->toBe(12);
});

it('releases the shrink on every quota of the type, one QuotaReleased per seat', function (): void {
    $brand = $this->withBrand();
    [$registration, $category, $event] = seatLedgerRow(10);

    Event::fake([QuotaReleased::class]);

    $result = seatLedger()->adjust($brand->id, $registration->id, 8, (string) Str::ulid());

    expect($result->ok)->toBeTrue()
        ->and($registration->fresh()->quota_units)->toBe(8)
        ->and($category->fresh()->consumed)->toBe(8)
        ->and($event->fresh()->consumed)->toBe(8);

    Event::assertDispatchedTimes(QuotaReleased::class, 4);
    Event::assertDispatched(QuotaReleased::class, fn (QuotaReleased $released): bool => $released->quotaId === $category->id && $released->releasedUnits === 1);
});

it('offers a seat a smaller row gives back to the waitlist of a single ticket on the same quota', function (): void {
    $brand = $this->withBrand();
    [$registration, $category] = seatLedgerRow(10, categoryCapacity: 10);

    $single = RegistrationType::factory()->forEvent($registration->event_id)->create();
    $single->quotas()->attach($category);
    $waiting = app(JoinWaitlist::class)->handle($single, (string) Str::ulid(), new SubmitRegistrationData(organizationName: null, billingRecipientName: 'Ada', billingEmail: null));

    seatLedger()->adjust($brand->id, $registration->id, 9, (string) Str::ulid());

    expect($waiting->fresh()->state)->toBe(WaitlistState::Offered)
        ->and($category->fresh()->consumed)->toBe(10);
});

it('refuses a growth some quota cannot take and writes nothing', function (): void {
    $brand = $this->withBrand();
    // The category quota has room for two more, the event quota for one.
    [$registration, $category, $event] = seatLedgerRow(10, categoryCapacity: 12, eventCapacity: 11);
    $changeId = (string) Str::ulid();

    Event::fake([QuotaExhausted::class]);

    $result = DB::transaction(fn (): SeatUnitAdjustment => seatLedger()->adjust($brand->id, $registration->id, 12, $changeId));

    expect($result->ok)->toBeFalse()
        ->and($result->refusal)->toBe(SeatUnitAdjustment::REFUSED_QUOTA_EXHAUSTED)
        ->and($registration->fresh()->quota_units)->toBe(10)
        ->and($category->fresh()->consumed)->toBe(10)
        ->and($event->fresh()->consumed)->toBe(10)
        ->and(DB::table('registration_seat_unit_receipts')->where('id', $changeId)->exists())->toBeFalse();

    Event::assertNotDispatched(QuotaExhausted::class);
});

it('announces a quota the growth exhausts', function (): void {
    $brand = $this->withBrand();
    [$registration, $category] = seatLedgerRow(10, categoryCapacity: 12);

    Event::fake([QuotaExhausted::class]);

    seatLedger()->adjust($brand->id, $registration->id, 12, (string) Str::ulid());

    Event::assertDispatched(QuotaExhausted::class, fn (QuotaExhausted $exhausted): bool => $exhausted->quotaId === $category->id);
});

it('applies the same change once', function (): void {
    $brand = $this->withBrand();
    [$registration, $category] = seatLedgerRow(10);
    $changeId = (string) Str::ulid();

    $first = seatLedger()->adjust($brand->id, $registration->id, 12, $changeId);
    $again = seatLedger()->adjust($brand->id, $registration->id, 12, $changeId);

    expect($first->replayed)->toBeFalse()
        ->and($again->ok)->toBeTrue()
        ->and($again->replayed)->toBeTrue()
        ->and($again->previousUnits)->toBe(10)
        ->and($again->seatUnits)->toBe(12)
        ->and($category->fresh()->consumed)->toBe(12)
        ->and($registration->fresh()->quota_units)->toBe(12);
});

it('changes nothing but the receipt for the same seat count', function (): void {
    $brand = $this->withBrand();
    [$registration, $category] = seatLedgerRow(10);

    $result = seatLedger()->adjust($brand->id, $registration->id, 10, (string) Str::ulid());

    expect($result->ok)->toBeTrue()
        ->and($category->fresh()->consumed)->toBe(10)
        ->and($registration->fresh()->quota_units)->toBe(10);
});

it('moves the units of a registration that held its quantity until now', function (): void {
    $brand = $this->withBrand();
    $quota = Quota::factory()->withCapacity(20)->consumed(1)->create();
    $type = RegistrationType::factory()->rowTicket()->create();
    $type->quotas()->attach($quota);
    $registration = Registration::factory()->forType($type)->create();

    $result = seatLedger()->adjust($brand->id, $registration->id, 10, (string) Str::ulid());

    expect($result->previousUnits)->toBe(1)
        ->and($quota->fresh()->consumed)->toBe(10)
        ->and($registration->fresh()->quota_units)->toBe(10);
});

it('releases what the ledger last set when the row ticket is cancelled', function (): void {
    $brand = $this->withBrand();
    [$registration, $category, $event] = seatLedgerRow(10);

    seatLedger()->adjust($brand->id, $registration->id, 8, (string) Str::ulid());
    seatLedger()->adjust($brand->id, $registration->id, 14, (string) Str::ulid());

    app(CancelRegistration::class)->handle($registration->fresh(), null, 'registrant-withdrew');

    expect($category->fresh()->consumed)->toBe(0)
        ->and($event->fresh()->consumed)->toBe(0);
});

it('refuses a registration that no longer holds units, an unknown one and a count below one', function (): void {
    $brand = $this->withBrand();
    [$registration, $category] = seatLedgerRow(10);
    $registration->forceFill(['status' => RegistrationStatus::Cancelled])->save();

    expect(seatLedger()->adjust($brand->id, $registration->id, 12, (string) Str::ulid())->refusal)
        ->toBe(SeatUnitAdjustment::REFUSED_NOT_HOLDING)
        ->and(seatLedger()->adjust($brand->id, (string) Str::ulid(), 12, (string) Str::ulid())->refusal)
        ->toBe(SeatUnitAdjustment::REFUSED_UNKNOWN_REGISTRATION)
        ->and(seatLedger()->adjust($brand->id, $registration->id, 0, (string) Str::ulid())->refusal)
        ->toBe(SeatUnitAdjustment::REFUSED_INVALID_UNITS)
        ->and($category->fresh()->consumed)->toBe(10);
});

it('never adjusts another brand\'s registration', function (): void {
    $this->withBrand();
    [$registration, $category] = seatLedgerRow(10);

    $result = seatLedger()->adjust((string) Str::ulid(), $registration->id, 12, (string) Str::ulid());

    expect($result->refusal)->toBe(SeatUnitAdjustment::REFUSED_UNKNOWN_REGISTRATION)
        ->and($category->fresh()->consumed)->toBe(10);
});

it('finds the quotas on the admin host, where no brand is in context', function (): void {
    $brand = $this->withBrand();
    [$registration, $category, $event] = seatLedgerRow(10, categoryCapacity: 11);

    // An organiser's row move in the console: an operator, no brand.
    app(BrandContext::class)->forget();
    app(OperatorContext::class)->set(Operator::factory()->create());

    $grown = seatLedger()->adjust($brand->id, $registration->id, 12, (string) Str::ulid());
    $shrunk = seatLedger()->adjust($brand->id, $registration->id, 9, (string) Str::ulid());

    expect($grown->refusal)->toBe(SeatUnitAdjustment::REFUSED_QUOTA_EXHAUSTED)
        ->and($shrunk->ok)->toBeTrue()
        ->and(Quota::withoutBrandScope()->whereKey($category->id)->sole()->consumed)->toBe(9)
        ->and(Quota::withoutBrandScope()->whereKey($event->id)->sole()->consumed)->toBe(9);
});

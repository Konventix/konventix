<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\CancelRegistration;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0071 point 3: a deferred order leaves the registration unconfirmed
 * with `payment_status = pending`, records what it waits for, and
 * announces the awaiting state so Resources can open the seat pick. The
 * confirmation gate is untouched — `OrderPaid` confirms as before.
 *
 * Helper names prefixed `deferredReg*` (.ai/rules/tests.md).
 */
function deferredRegType(bool $approval = false): RegistrationType
{
    $factory = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced()
        ->withGrants([new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)]);

    return ($approval ? $factory->requiringApproval() : $factory)->create();
}

function deferredRegRegistration(RegistrationType $type, RegistrationStatus $status = RegistrationStatus::Submitted, int $quantity = 1): Registration
{
    return Registration::factory()->forType($type)->quantity($quantity)->create([
        'status' => $status,
        'payment_status' => PaymentStatus::Pending,
        'cart_hold_expires_at' => now()->addMinutes(30),
    ]);
}

function deferredRegOrderEvent(Registration $registration, string $provider = 'bank_transfer'): OrderSettlementDeferred
{
    return new OrderSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        provider: $provider,
        settlementAccountId: (string) Str::ulid(),
        dueOn: $provider === 'bank_transfer' ? '2026-10-05' : null,
    );
}

it('records the deferral, keeps the registration unconfirmed and pending, and announces it with the grants', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType(), quantity: 2);

    event(deferredRegOrderEvent($registration));

    $registration->refresh();
    expect($registration->settlement_deferred_via)->toBe('bank_transfer')
        ->and($registration->status)->toBe(RegistrationStatus::Submitted)
        ->and($registration->payment_status)->toBe(PaymentStatus::Pending)
        ->and($registration->cart_hold_expires_at)->toBeNull();

    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->registrationId === $registration->id
        && $e->brandId === $registration->brand_id
        && $e->eventId === $registration->event_id
        && $e->registrationTypeId === $registration->registration_type_id
        && $e->registrantUserId === $registration->registrant_user_id
        && $e->provider === 'bank_transfer'
        && $e->grants[0]['kind'] === 'admission'
        && $e->grants[0]['quantity'] === 2);
});

it('takes a cart order\'s registration line through the line twin', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());

    event(new OrderLineSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        provider: 'on_site',
        settlementAccountId: (string) Str::ulid(),
        dueOn: null,
    ));

    expect($registration->fresh()->settlement_deferred_via)->toBe('on_site');
    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->provider === 'on_site');
});

it('ignores a product line and an order that settles something else', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());

    event(new OrderLineSettlementDeferred((string) Str::ulid(), $registration->brand_id, 'product', $registration->id, (string) Str::ulid(), 'on_site', (string) Str::ulid(), null));
    event(new OrderSettlementDeferred((string) Str::ulid(), $registration->brand_id, 'cart', $registration->id, 'on_site', (string) Str::ulid(), null));

    expect($registration->fresh()->settlement_deferred_via)->toBeNull();
    Event::assertNotDispatched(RegistrationAwaitingDeferredSettlement::class);
});

it('announces once, not again when the payer switches provider', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());

    event(deferredRegOrderEvent($registration, 'bank_transfer'));
    event(deferredRegOrderEvent($registration, 'on_site'));

    expect($registration->fresh()->settlement_deferred_via)->toBe('on_site');
    Event::assertDispatchedTimes(RegistrationAwaitingDeferredSettlement::class, 1);
});

it('waits for approval before it announces, and announces on approval', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType(approval: true));

    event(deferredRegOrderEvent($registration));

    expect($registration->fresh()->settlement_deferred_via)->toBe('bank_transfer');
    Event::assertNotDispatched(RegistrationAwaitingDeferredSettlement::class);

    app(ApproveRegistration::class)->handle($registration->fresh(), (string) Str::ulid());

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Approved);
    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->registrationId === $registration->id);
});

it('records a confirmed (reversed) registration\'s choice without announcing it again', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType(), RegistrationStatus::Confirmed);

    event(deferredRegOrderEvent($registration, 'on_site'));

    expect($registration->fresh()->settlement_deferred_via)->toBe('on_site');
    Event::assertNotDispatched(RegistrationAwaitingDeferredSettlement::class);
});

it('confirms on OrderPaid as before and keeps the record of how it was paid', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class, RegistrationConfirmed::class]);
    $registration = deferredRegRegistration(deferredRegType());
    event(deferredRegOrderEvent($registration));

    event(new OrderPaid(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        amountPaid: '35.70',
        currency: 'EUR',
        paidAt: now()->toIso8601String(),
        settlementMethod: 'bank_transfer',
    ));

    $registration->refresh();
    expect($registration->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->payment_status)->toBe(PaymentStatus::Paid)
        ->and($registration->settlement_deferred_via)->toBe('bank_transfer');
    Event::assertDispatched(RegistrationConfirmed::class);
});

it('clears the deferral on cancellation', function (): void {
    $this->withBrand();
    $registration = deferredRegRegistration(deferredRegType());
    event(deferredRegOrderEvent($registration));

    app(CancelRegistration::class)->handle($registration->fresh(), null, 'not_paid');

    expect($registration->fresh()->settlement_deferred_via)->toBeNull()
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled);
});

it('does not announce on approval when the payment landed after the caller loaded the registration', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType(approval: true));
    event(deferredRegOrderEvent($registration));

    $stale = $registration->fresh();
    $registration->forceFill(['payment_status' => PaymentStatus::Paid])->save();

    app(ApproveRegistration::class)->handle($stale, (string) Str::ulid());

    Event::assertNotDispatched(RegistrationAwaitingDeferredSettlement::class);
});

it('leaves a paid registration alone', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());
    $registration->forceFill(['payment_status' => PaymentStatus::Paid])->save();

    event(deferredRegOrderEvent($registration));

    expect($registration->fresh()->settlement_deferred_via)->toBeNull();
    Event::assertNotDispatched(RegistrationAwaitingDeferredSettlement::class);
});

function deferredRegLineEvent(Registration $registration, ?string $brandId = null, string $provider = 'bank_transfer'): OrderLineSettlementDeferred
{
    return new OrderLineSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $brandId ?? $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        provider: $provider,
        settlementAccountId: (string) Str::ulid(),
        dueOn: $provider === 'bank_transfer' ? '2026-10-05' : null,
    );
}

it('announces a cart order once when its order event and its registration line event arrive together', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());

    // What a cart order emits: the order-level event (settles a cart, so
    // Registration ignores it) and one line event per registration.
    event(new OrderSettlementDeferred((string) Str::ulid(), $registration->brand_id, 'cart', (string) Str::ulid(), 'bank_transfer', (string) Str::ulid(), '2026-10-05'));
    event(deferredRegLineEvent($registration));

    expect($registration->fresh()->settlement_deferred_via)->toBe('bank_transfer');
    Event::assertDispatchedTimes(RegistrationAwaitingDeferredSettlement::class, 1);

    // And both levels naming the same registration still announce once.
    $direct = deferredRegRegistration(deferredRegType());
    event(deferredRegOrderEvent($direct));
    event(deferredRegLineEvent($direct));

    expect($direct->fresh()->settlement_deferred_via)->toBe('bank_transfer');
    Event::assertDispatchedTimes(RegistrationAwaitingDeferredSettlement::class, 2);
});

it('ignores a line event that names another brand\'s registration', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());

    event(deferredRegLineEvent($registration, brandId: (string) Str::ulid()));

    $registration->refresh();
    expect($registration->settlement_deferred_via)->toBeNull()
        ->and($registration->cart_hold_expires_at)->not->toBeNull();
    Event::assertNotDispatched(RegistrationAwaitingDeferredSettlement::class);
});

it('takes the same line event twice as one deferral', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());
    $event = deferredRegLineEvent($registration, provider: 'on_site');

    event($event);
    event($event);

    expect($registration->fresh()->settlement_deferred_via)->toBe('on_site');
    Event::assertDispatchedTimes(RegistrationAwaitingDeferredSettlement::class, 1);
});

it('records an invoice chosen at checkout as the deferral, with no account, and confirms on the payment (#619)', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class, RegistrationConfirmed::class]);
    $registration = deferredRegRegistration(deferredRegType());

    // ADR-0091 point 2: a deferred route without an account, due on the
    // Rechnung's date. Registration reads neither.
    event(new OrderLineSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        provider: 'invoice',
        settlementAccountId: null,
        dueOn: '2026-11-16',
    ));

    $registration->refresh();
    expect($registration->settlement_deferred_via)->toBe('invoice')
        ->and($registration->status)->toBe(RegistrationStatus::Submitted)
        ->and($registration->payment_status)->toBe(PaymentStatus::Pending)
        ->and($registration->cart_hold_expires_at)->toBeNull();
    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->provider === 'invoice');
    Event::assertNotDispatched(RegistrationConfirmed::class);

    // `on_payment`: the ticket comes when the invoice is booked paid.
    event(new OrderPaid(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        amountPaid: '35.70',
        currency: 'EUR',
        paidAt: now()->toIso8601String(),
        settlementMethod: 'manual',
    ));

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->fresh()->settlement_deferred_via)->toBe('invoice');
});

it('carries the bank transfer\'s day on the announcement, and none for the entrance (#614)', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $transfer = deferredRegRegistration(deferredRegType());
    $door = deferredRegRegistration(deferredRegType());

    event(deferredRegOrderEvent($transfer, 'bank_transfer'));
    event(deferredRegOrderEvent($door, 'on_site'));

    expect($transfer->fresh()->settlement_deferred_due_on?->toDateString())->toBe('2026-10-05')
        ->and($door->fresh()->settlement_deferred_due_on)->toBeNull();
    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->registrationId === $transfer->id && $e->dueOn === '2026-10-05');
    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->registrationId === $door->id && $e->dueOn === null);
});

it('carries the day through a cart order\'s registration line too (#614)', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());

    event(new OrderLineSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        provider: 'bank_transfer',
        settlementAccountId: (string) Str::ulid(),
        dueOn: '2026-11-20',
    ));

    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->dueOn === '2026-11-20');
});

it('keeps the day until the approval that announces it (#614)', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType(approval: true));

    event(deferredRegOrderEvent($registration));
    Event::assertNotDispatched(RegistrationAwaitingDeferredSettlement::class);
    expect($registration->fresh()->settlement_deferred_due_on?->toDateString())->toBe('2026-10-05');

    app(ApproveRegistration::class)->handle($registration->fresh(), (string) Str::ulid());

    Event::assertDispatched(RegistrationAwaitingDeferredSettlement::class, fn (RegistrationAwaitingDeferredSettlement $e): bool => $e->registrationId === $registration->id && $e->dueOn === '2026-10-05');
});

it('replaces the stored day on a new start without announcing again, and clears it on cancellation (#614)', function (): void {
    $this->withBrand();
    Event::fake([RegistrationAwaitingDeferredSettlement::class]);
    $registration = deferredRegRegistration(deferredRegType());

    event(deferredRegOrderEvent($registration, 'bank_transfer'));
    event(new OrderSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        provider: 'bank_transfer',
        settlementAccountId: (string) Str::ulid(),
        dueOn: '2026-10-12',
    ));

    expect($registration->fresh()->settlement_deferred_due_on?->toDateString())->toBe('2026-10-12');
    Event::assertDispatchedTimes(RegistrationAwaitingDeferredSettlement::class, 1);

    app(CancelRegistration::class)->handle($registration->fresh(), null, 'not_paid');

    expect($registration->fresh()->settlement_deferred_due_on)->toBeNull();
});

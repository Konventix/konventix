<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Events\OrderLineReversed;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Registration\Actions\CancelPendingRegistrationForCart;
use Konventix\Registration\Actions\CancelRegistrationForUndoneOrder;
use Konventix\Registration\Actions\ConfirmRegistration;
use Konventix\Registration\Actions\ExpireWaitlistOffers;
use Konventix\Registration\Actions\PromoteFromWaitlist;
use Konventix\Registration\Actions\RecordDeferredSettlementForRegistration;
use Konventix\Registration\Actions\RecordOrderPaidForRegistration;
use Konventix\Registration\Actions\RecordPayableLapsed;
use Konventix\Registration\Actions\RecordPaymentReversedForRegistration;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Enums\CartHoldEnded;
use Konventix\Registration\Enums\EntryConditionAssertionState;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Events\QuotaReleased;
use Konventix\Registration\Listeners\CancelPendingRegistrationOnCartLineGone;
use Konventix\Registration\Listeners\CancelRegistrationOnOrderLineCancelled;
use Konventix\Registration\Listeners\CancelRegistrationOnOrderUndone;
use Konventix\Registration\Listeners\PromoteOnQuotaReleased;
use Konventix\Registration\Listeners\RecordDeferredSettlementOnOrderLineSettlementDeferred;
use Konventix\Registration\Listeners\RecordDeferredSettlementOnOrderSettlementDeferred;
use Konventix\Registration\Listeners\RecordDoorVerification;
use Konventix\Registration\Listeners\RecordPaymentOnOrderLineSettled;
use Konventix\Registration\Listeners\RecordPaymentOnOrderPaid;
use Konventix\Registration\Listeners\RecordReversalOnOrderLineReversed;
use Konventix\Registration\Listeners\RecordReversalOnPaymentReversed;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Konventix\Registration\Settlement\AnnounceAwaitingDeferredSettlement;
use Konventix\Registration\Settlement\RequestSettlement;

/**
 * ADR-0015 step 2 for Registration's inner and system Actions (addendum
 * §2.2 R7 rows, §2.4): each is refused to a person (audited, logged,
 * nothing written), each system path dispatches under its own actor name —
 * proven at runtime by recording `ActorContext::current()` while the row is
 * written — and the settlement emitters live outside `src/Actions` (R2).
 * The listeners are called directly with a hand-built Commerce/Admission
 * event so only Registration's half runs. Nobody is signed in.
 *
 * Helpers are prefixed `regSystemPaths`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * Records which actor was current each time a `$model` row was saved.
 * Without a dispatch there is no actor at all, so `null` would show up.
 *
 * @param  class-string  $model
 * @return ArrayObject<int, string|null>
 */
function regSystemPathsActorsOnSave(string $model): ArrayObject
{
    $seen = new ArrayObject;

    Event::listen('eloquent.saved: '.$model, function () use ($seen): void {
        $seen->append(app(ActorContext::class)->current()?->id);
    });

    return $seen;
}

it('keeps the settlement emitters outside src/Actions and drops the unused billing edit', function (): void {
    expect(class_exists('Konventix\\Registration\\Actions\\RequestSettlement'))->toBeFalse()
        ->and(class_exists('Konventix\\Registration\\Actions\\AnnounceAwaitingDeferredSettlement'))->toBeFalse()
        ->and(class_exists('Konventix\\Registration\\Actions\\UpdateBillingParty'))->toBeFalse()
        ->and(class_exists(RequestSettlement::class))->toBeTrue()
        ->and(class_exists(AnnounceAwaitingDeferredSettlement::class))->toBeTrue();
});

// --- R7: refused to a person -------------------------------------------------

it('refuses ConfirmRegistration to a person, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();

    registrationAssertDenied(ConfirmRegistration::class, $registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('refuses RecordPayableLapsed to a person, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => PaymentStatus::Pending]);

    registrationAssertDenied(RecordPayableLapsed::class, $registration, CartHoldEnded::Expired->value);

    expect($registration->fresh()->payable_lapsed_at)->toBeNull();
});

it('refuses RecordOrderPaidForRegistration to a person, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);

    registrationAssertDenied(RecordOrderPaidForRegistration::class, $registration->id, $registration->brand_id);

    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Pending);
});

it('refuses RecordDeferredSettlementForRegistration to a person, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);

    registrationAssertDenied(RecordDeferredSettlementForRegistration::class, $registration->id, $registration->brand_id, 'bank_transfer');

    expect($registration->fresh()->settlement_deferred_via)->toBeNull();
});

it('refuses RecordPaymentReversedForRegistration to a person, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => PaymentStatus::Paid]);

    registrationAssertDenied(RecordPaymentReversedForRegistration::class, $registration->id, $registration->brand_id);

    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Paid);
});

it('refuses CancelRegistrationForUndoneOrder to a person, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();

    registrationAssertDenied(CancelRegistrationForUndoneOrder::class, $registration->brand_id, $registration->id, CancelRegistrationForUndoneOrder::REASON_ORDER_REFUNDED);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('refuses CancelPendingRegistrationForCart to a person, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);

    registrationAssertDenied(CancelPendingRegistrationForCart::class, $registration->brand_id, $registration->id, CartHoldEnded::Expired);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('refuses PromoteFromWaitlist to a person, audited', function (): void {
    $this->withBrand();
    $quota = Quota::factory()->withCapacity(1)->create();
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach($quota);
    $entry = WaitlistEntry::factory()->forType($type)->create();

    registrationAssertDenied(PromoteFromWaitlist::class, $quota->id, $quota->brand_id);

    expect($entry->fresh()->state)->toBe(WaitlistState::Queued);
});

it('refuses ExpireWaitlistOffers to a person, audited', function (): void {
    $this->withBrand();
    $entry = WaitlistEntry::factory()->forType(RegistrationType::factory()->create())->offered()->create([
        'offer_expires_at' => now()->subMinute(),
    ]);

    registrationAssertDenied(ExpireWaitlistOffers::class);

    expect($entry->fresh()->state)->toBe(WaitlistState::Offered);
});

it('lets a named system actor confirm, the inner Action no person may run on its own', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();

    app(ActionDispatcher::class)->as(Actor::system('registration:test'))->dispatch(ConfirmRegistration::class, $registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed);
});

// --- §2.4: every system path under its name ---------------------------------

it('records an order payment as registration:order-paid, with nobody signed in', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    expect(auth()->check())->toBeFalse();

    app(RecordPaymentOnOrderPaid::class)->handle(new OrderPaid(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        amountPaid: '35.70',
        currency: 'EUR',
        paidAt: now()->toIso8601String(),
        settlementMethod: 'manual',
    ));

    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:order-paid');
});

it('records a settled cart line as registration:order-paid', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(RecordPaymentOnOrderLineSettled::class)->handle(new OrderLineSettled(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        amountGross: '35.70',
        currency: 'EUR',
        paidAt: now()->toIso8601String(),
        settlementAccountId: null,
    ));

    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:order-paid');
});

it('records a deferred order as registration:order-deferred', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(RecordDeferredSettlementOnOrderSettlementDeferred::class)->handle(new OrderSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        provider: 'bank_transfer',
        settlementAccountId: (string) Str::ulid(),
        dueOn: '2026-10-05',
    ));

    expect($registration->fresh()->settlement_deferred_via)->toBe('bank_transfer')
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:order-deferred');
});

it('records a deferred cart line as registration:order-deferred', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(RecordDeferredSettlementOnOrderLineSettlementDeferred::class)->handle(new OrderLineSettlementDeferred(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        provider: 'bank_transfer',
        settlementAccountId: (string) Str::ulid(),
        dueOn: '2026-10-05',
    ));

    expect($registration->fresh()->settlement_deferred_via)->toBe('bank_transfer')
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:order-deferred');
});

it('records a reversed payment as registration:payment-reversed', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => PaymentStatus::Paid]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(RecordReversalOnPaymentReversed::class)->handle(new PaymentReversed(
        reversalId: (string) Str::ulid(),
        paymentId: (string) Str::ulid(),
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        kind: 'return',
        amount: '35.70',
        currency: 'EUR',
        settlementMethod: 'stripe',
        settlementAccountId: null,
        providerReference: 'dp_'.Str::random(12),
        reasonCode: 'insufficient_funds',
        repayDueOn: now()->addDays(7)->toDateString(),
        reversedAt: now()->toIso8601String(),
    ));

    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Pending)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:payment-reversed');
});

it('records a reversed cart line as registration:payment-reversed', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => PaymentStatus::Paid]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(RecordReversalOnOrderLineReversed::class)->handle(new OrderLineReversed(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        amountGross: '35.70',
        currency: 'EUR',
        reversedAt: now()->toIso8601String(),
        settlementAccountId: null,
    ));

    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Pending)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:payment-reversed');
});

it('cancels for a refunded order as registration:order-undone', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(CancelRegistrationOnOrderUndone::class)->handle(new OrderRefunded(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        amountRefunded: '35.70',
        currency: 'EUR',
        creditNoteId: (string) Str::ulid(),
        reasonCode: 'goodwill',
        refundedAt: now()->toIso8601String(),
        whole: true,
    ));

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:order-undone');
});

it('lapses a confirmed payable for an expired payment window as registration:order-undone', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => PaymentStatus::Pending]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(CancelRegistrationOnOrderUndone::class)->handle(new OrderCancelled(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        cancelledByUserId: null,
        reasonCode: 'payment_window_expired',
        creditNoteId: null,
        cancelledAt: now()->toIso8601String(),
    ));

    expect($registration->fresh()->payable_lapsed_at)->not->toBeNull()
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:order-undone');
});

it('cancels for a refunded cart line as registration:order-undone', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(CancelRegistrationOnOrderLineCancelled::class)->handle(new OrderLineCancelled(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        reasonCode: 'order_refunded',
        cancelledByUserId: null,
        cancelledAt: now()->toIso8601String(),
    ));

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:order-undone');
});

it('gives up a pending registration whose cart line expired as registration:cart-line-gone', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create(['payment_status' => PaymentStatus::Pending]);
    $seen = regSystemPathsActorsOnSave(Registration::class);

    app(CancelPendingRegistrationOnCartLineGone::class)->handle(new CartLineExpired(
        cartId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        requestKey: $registration->id,
        expiredAt: now()->toIso8601String(),
    ));

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:cart-line-gone');
});

it('promotes the waitlist for a released quota as registration:waitlist-promote', function (): void {
    $this->withBrand();
    $quota = Quota::factory()->withCapacity(1)->create();
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach($quota);
    $entry = WaitlistEntry::factory()->forType($type)->create();
    $seen = regSystemPathsActorsOnSave(WaitlistEntry::class);

    app(PromoteOnQuotaReleased::class)->handle(new QuotaReleased(
        quotaId: $quota->id,
        releasedUnits: 1,
        releasedAt: now()->toIso8601String(),
    ));

    expect($entry->fresh()->state)->toBe(WaitlistState::Offered)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:waitlist-promote');
});

it('writes back a door decision as registration:door-verification', function (): void {
    $this->withBrand();
    $condition = EntryCondition::factory()->student()->create();
    $type = RegistrationType::factory()->create();
    $type->entryConditions()->attach($condition->id, ['position' => 0]);
    $registration = app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), entryConditionSubmission([$condition->id]));
    $seen = regSystemPathsActorsOnSave(EntryConditionAssertion::class);

    app(RecordDoorVerification::class)->handle(new AdmissionCheckedIn(
        checkInId: 'check-in-1',
        admissionId: (string) Str::ulid(),
        registrationId: $registration->id,
        eventId: $registration->event_id,
        brandId: $registration->brand_id,
        eventDayId: null,
        checkpointId: null,
        direction: 'in',
        scannedAt: now()->toIso8601String(),
        conditionsChecked: [['key' => $condition->key, 'outcome' => 'confirmed']],
    ));

    expect(EntryConditionAssertion::withoutBrandScope()->sole()->state)->toBe(EntryConditionAssertionState::Verified)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:door-verification');
});

it('expires lapsed offers from the scheduled command as registration:expire-waitlist-offers', function (): void {
    $this->withBrand();
    $entry = WaitlistEntry::factory()->forType(RegistrationType::factory()->create())->offered()->create([
        'offer_expires_at' => now()->subMinute(),
    ]);
    $seen = regSystemPathsActorsOnSave(WaitlistEntry::class);

    $this->artisan('registration:expire-waitlist-offers')->assertSuccessful();

    expect($entry->fresh()->state)->toBe(WaitlistState::Expired)
        ->and($seen->getArrayCopy())->not->toBeEmpty()->each->toBe('registration:expire-waitlist-offers');
});

<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\RegistrationLinePlacedInCart;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * ADR-0081 / spec §3.4: one rule for a lapsed payable. A confirmed
 * registration stays confirmed and records `payable_lapsed_at`, whichever
 * path the payable lapsed on (cart line or legacy direct order); a
 * provisional one is cancelled; a new line clears the lapse.
 *
 * Helper names prefixed `lapsedPayable*`: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
function lapsedPayableRegistration(RegistrationStatus $status): Registration
{
    return Registration::factory()->create([
        'status' => $status,
        'payment_status' => PaymentStatus::Pending,
        'confirmed_at' => $status === RegistrationStatus::Confirmed ? now() : null,
    ]);
}

function lapsedPayableLineExpired(Registration $registration): void
{
    event(new CartLineExpired(
        cartId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        requestKey: $registration->id,
        expiredAt: now()->toIso8601String(),
    ));
}

function lapsedPayableOrderExpired(Registration $registration): void
{
    event(new OrderCancelled(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        cancelledByUserId: null,
        reasonCode: 'payment_window_expired',
        creditNoteId: null,
        cancelledAt: now()->toIso8601String(),
    ));
}

function lapsedPayableScrape(): string
{
    config()->set('health.endpoint_secret', 'metrics-test-secret');

    return test()->withHeader('Authorization', 'Bearer metrics-test-secret')->get('/metrics')->assertOk()->getContent();
}

it('cancels a provisional registration whose cart line expires', function (): void {
    $this->withBrand();
    $registration = lapsedPayableRegistration(RegistrationStatus::Submitted);

    lapsedPayableLineExpired($registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($registration->fresh()->payable_lapsed_at)->toBeNull();
});

it('keeps a confirmed registration whose cart line expires, records the lapse and counts it', function (): void {
    $brand = $this->withBrand();
    $registration = lapsedPayableRegistration(RegistrationStatus::Confirmed);

    lapsedPayableLineExpired($registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->fresh()->payable_lapsed_at)->not->toBeNull()
        ->and(lapsedPayableScrape())
        ->toContain('konventix_confirmed_registrations_kept_total{brand="'.$brand->slug.'",trigger="cart_expired"} 1');
});

it('keeps a confirmed registration whose legacy direct order lapses, with the same record', function (): void {
    $brand = $this->withBrand();
    $registration = lapsedPayableRegistration(RegistrationStatus::Confirmed);

    lapsedPayableOrderExpired($registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->fresh()->payable_lapsed_at)->not->toBeNull()
        ->and(lapsedPayableScrape())
        ->toContain('konventix_confirmed_registrations_kept_total{brand="'.$brand->slug.'",trigger="payment_window_expired"} 1');
});

it('cancels a provisional registration whose legacy direct order lapses', function (): void {
    $this->withBrand();
    $registration = lapsedPayableRegistration(RegistrationStatus::Submitted);

    lapsedPayableOrderExpired($registration);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($registration->fresh()->payable_lapsed_at)->toBeNull();
});

it('clears the lapse when a new line is placed for the registration', function (): void {
    $this->withBrand();
    $registration = lapsedPayableRegistration(RegistrationStatus::Confirmed);
    $registration->forceFill(['payable_lapsed_at' => now()->subHour()])->save();

    event(new RegistrationLinePlacedInCart(
        cartId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        registrationId: $registration->id,
        requestKey: (string) Str::ulid(),
        holdExpiresAt: now()->addMinutes(20)->toIso8601String(),
    ));

    expect($registration->fresh()->payable_lapsed_at)->toBeNull()
        ->and($registration->fresh()->cart_hold_expires_at)->not->toBeNull();
});

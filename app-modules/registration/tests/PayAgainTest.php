<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\CartLine;
use Konventix\Identity\Models\User;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0081 point 5 (D-SRO-05): a confirmed registrant whose payable lapsed
 * pays again from their own registration. Real listeners, real routes.
 *
 * Helper names prefixed `payAgain`: Pest helpers are process-global.
 */
function payAgainRegistration(User $user, bool $lapsed = true, RegistrationStatus $status = RegistrationStatus::Confirmed, PaymentStatus $payment = PaymentStatus::Pending): Registration
{
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->priced(unitAmountNet: '30.00')
        ->create();

    return Registration::factory()->forType($type)->forRegistrant((string) $user->getKey())->create([
        'status' => $status,
        'payment_status' => $payment,
        'confirmed_at' => $status === RegistrationStatus::Confirmed ? now() : null,
        'payable_lapsed_at' => $lapsed ? now()->subHour() : null,
        'billing_recipient_name' => 'Ada Lovelace',
        'billing_email' => 'ada@example.test',
    ]);
}

function payAgainLines(): int
{
    return CartLine::withoutBrandScope()->where('kind', CartLineKind::Registration)->count();
}

it('puts a lapsed confirmed registration back in the cart and clears the lapse', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $registration = payAgainRegistration($user);

    $this->actingAs($user)
        ->post(route('registration.mine.pay', ['registration' => $registration->id], absolute: false))
        ->assertRedirect('/cart');

    expect(payAgainLines())->toBe(1)
        ->and($registration->fresh()->payable_lapsed_at)->toBeNull();
});

// Addendum §5 #1 (R4): someone else's registration is not found.
it('answers another person with 404', function (): void {
    $this->withBrand();
    $registration = payAgainRegistration(User::factory()->create());

    $this->actingAs(User::factory()->create())
        ->post(route('registration.mine.pay', ['registration' => $registration->id], absolute: false))
        ->assertNotFound();

    expect(payAgainLines())->toBe(0);
});

it('requests nothing when the payable has not lapsed, is provisional or is paid', function (string $case): void {
    $this->withBrand();
    $user = User::factory()->create();
    $registration = match ($case) {
        'not lapsed' => payAgainRegistration($user, lapsed: false),
        'provisional' => payAgainRegistration($user, status: RegistrationStatus::Submitted),
        'paid' => payAgainRegistration($user, payment: PaymentStatus::Paid),
    };

    $this->actingAs($user)
        ->post(route('registration.mine.pay', ['registration' => $registration->id], absolute: false))
        ->assertRedirect(route('registration.mine.show', ['registration' => $registration->id], absolute: false));

    expect(payAgainLines())->toBe(0);
})->with(['not lapsed', 'provisional', 'paid']);

it('is harmless to press twice', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $registration = payAgainRegistration($user);

    $this->actingAs($user)->post(route('registration.mine.pay', ['registration' => $registration->id], absolute: false));
    $this->actingAs($user)->post(route('registration.mine.pay', ['registration' => $registration->id], absolute: false));

    expect(payAgainLines())->toBe(1);
});

it('offers the pay-again url only for the lapsed case', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $lapsed = payAgainRegistration($user);
    $fine = payAgainRegistration($user, lapsed: false);

    $this->actingAs($user)
        ->get(route('registration.mine.show', ['registration' => $lapsed->id], absolute: false))
        ->assertInertia(fn (Assert $page) => $page->where('payAgainUrl', route('registration.mine.pay', ['registration' => $lapsed->id], absolute: false)));

    $this->actingAs($user)
        ->get(route('registration.mine.show', ['registration' => $fine->id], absolute: false))
        ->assertInertia(fn (Assert $page) => $page->where('payAgainUrl', null));
});

<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Registration\Enums\CartHoldEnded;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * #693 (review S3): a person cannot sit on a whole ticket type with unpaid
 * reservations, and the registration POST is throttled per account. The
 * journeys that must keep working are the point: a retry after an abandoned
 * or expired checkout, a paid-up buyer, another ticket, an invoice type.
 */
function openCapType(RegistrationSettlement $settlement = RegistrationSettlement::Instant): RegistrationType
{
    return RegistrationType::factory()
        ->settlement($settlement)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced(unitAmountNet: '30.00')
        ->create();
}

/** @param  array<string, mixed>  $state */
function openCapRegistrations(RegistrationType $type, User $user, int $count, array $state = []): void
{
    Registration::factory()->count($count)->forType($type)->forRegistrant($user->id)->create($state + [
        'status' => RegistrationStatus::Submitted,
        'payment_status' => PaymentStatus::Pending,
    ]);
}

function openCapPost(object $test, RegistrationType $type, User $user)
{
    return $test->actingAs($user)->post("/events/{$type->event_id}/register/{$type->id}", [
        'organizationName' => null,
        'billingRecipientName' => 'Ada Lovelace',
        'billingEmail' => 'ada@example.test',
        'billingAddressLine' => 'Teststrasse 1',
        'billingPostalCode' => '10115',
        'billingCity' => 'Berlin',
        'billingCountryCode' => 'DE',
    ]);
}

it('refuses a sixth open unpaid registration of one type and says what to do', function (): void {
    $this->withBrand();
    $type = openCapType();
    $user = User::factory()->create();
    openCapRegistrations($type, $user, 5);

    openCapPost($this, $type, $user)->assertSessionHasErrors([
        'quantity' => __('You already have :count unpaid registrations for this ticket. Pay for them in your cart or remove ones you do not need, then register again.', ['count' => 5]),
    ]);

    expect(Registration::count())->toBe(5);
});

it('answers in German too', function (): void {
    app()->setLocale('de');

    expect(__('You already have :count unpaid registrations for this ticket. Pay for them in your cart or remove ones you do not need, then register again.', ['count' => 5]))
        ->toContain('5 unbezahlte Anmeldungen');
});

it('accepts the fifth, and a registration of another type or by another person', function (): void {
    $this->withBrand();
    $type = openCapType();
    $other = openCapType();
    $user = User::factory()->create();
    openCapRegistrations($type, $user, 4);
    openCapRegistrations($type, User::factory()->create(), 5);
    openCapRegistrations($other, $user, 5);

    openCapPost($this, $type, $user)->assertSessionHasNoErrors();

    expect(Registration::query()->where('registrant_user_id', $user->id)->where('registration_type_id', $type->id)->count())->toBe(5);
});

it('never counts an abandoned, expired, lapsed, cancelled, paid or in-transit registration', function (): void {
    $this->withBrand();
    $type = openCapType();
    $user = User::factory()->create();

    Registration::factory()->count(2)->forType($type)->forRegistrant($user->id)->abandonedCheckout(CartHoldEnded::Expired)->create();
    Registration::factory()->forType($type)->forRegistrant($user->id)->abandonedCheckout(CartHoldEnded::Removed)->create();
    Registration::factory()->forType($type)->forRegistrant($user->id)->cancelled()->create();
    openCapRegistrations($type, $user, 2, ['cart_hold_expires_at' => now()->subMinute()]);
    openCapRegistrations($type, $user, 2, ['status' => RegistrationStatus::Confirmed, 'payable_lapsed_at' => now()->subHour()]);
    openCapRegistrations($type, $user, 2, ['status' => RegistrationStatus::Confirmed, 'payment_status' => PaymentStatus::Paid]);
    openCapRegistrations($type, $user, 2, ['settlement_deferred_via' => 'bank-transfer']);

    openCapPost($this, $type, $user)->assertSessionHasNoErrors();
});

it('counts a live cart hold and an approved or confirmed unpaid registration', function (): void {
    $this->withBrand();
    $type = openCapType();
    $user = User::factory()->create();
    openCapRegistrations($type, $user, 2, ['cart_hold_expires_at' => now()->addMinutes(10)]);
    openCapRegistrations($type, $user, 2, ['status' => RegistrationStatus::Approved]);
    openCapRegistrations($type, $user, 1, ['status' => RegistrationStatus::Confirmed]);

    openCapPost($this, $type, $user)->assertSessionHasErrors('quantity');
});

it('leaves invoice-settled types and a switched-off cap alone', function (): void {
    $this->withBrand();
    $invoice = openCapType(RegistrationSettlement::Invoice);
    $user = User::factory()->create();
    openCapRegistrations($invoice, $user, 6);

    openCapPost($this, $invoice, $user)->assertSessionHasNoErrors();

    expect(Registration::query()->where('registration_type_id', $invoice->id)->count())->toBe(7);

    $type = openCapType();
    openCapRegistrations($type, $user, 5);
    config(['registration.max_open_unpaid_per_type' => 0]);

    openCapPost($this, $type, $user)->assertSessionHasNoErrors();
});

it('takes the cap from config', function (): void {
    $this->withBrand();
    config(['registration.max_open_unpaid_per_type' => 2]);
    $type = openCapType();
    $user = User::factory()->create();
    openCapRegistrations($type, $user, 2);

    openCapPost($this, $type, $user)->assertSessionHasErrors('quantity');
});

it('throttles the registration POST per account, far above a person fixing a form', function (): void {
    $this->withBrand();
    $type = openCapType();
    $user = User::factory()->create();
    $other = User::factory()->create();

    // Invalid on purpose: every attempt is a form error, never a registration.
    foreach (range(1, 30) as $attempt) {
        $this->actingAs($user)
            ->post("/events/{$type->event_id}/register/{$type->id}", ['billingEmail' => 'nope'])
            ->assertSessionHasErrors('billingEmail');
    }

    $this->actingAs($user)
        ->post("/events/{$type->event_id}/register/{$type->id}", ['billingEmail' => 'nope'])
        ->assertStatus(429);

    $this->actingAs($other)
        ->post("/events/{$type->event_id}/register/{$type->id}", ['billingEmail' => 'nope'])
        ->assertSessionHasErrors('billingEmail');
});

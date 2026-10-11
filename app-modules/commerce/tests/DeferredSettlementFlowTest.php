<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OnSiteSettlementAdapter;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus as RegistrationPaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Resources\Models\ResourceClaim;

/**
 * Final review M4 and M3 (#357). M4: one pass across the module seams with
 * every real listener — the payer chooses the entrance at the cart
 * checkout, Registration records the wait, Resources opens the seat claim,
 * the console books the money, Registration confirms, Admission issues.
 * M3: the sweep cancelling an order between the refusal check and the
 * start answers with the refusal, not a 500.
 *
 * Helper names prefixed `deferredFlow*` (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
});

function deferredFlowBrand(): Brand
{
    // The brand keeps the operator it was made with: the console admin of
    // `commerceOperator()` is that operator's (ADR-0015 brand isolation).
    return test()->withBrand();
}

/**
 * A submitted, unpaid registration for a seated type: one admission and
 * one seat to pick.
 */
function deferredFlowSeatedRegistration(Brand $brand, string $registrantUserId): Registration
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $category = seatingCategory($eventId);

    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced()
        ->withGrants([
            new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1),
            new GrantData(kind: GrantKind::Seating, role: 'seat', quantity: 1, resourceTypeIds: [$category->id], seatingMode: SeatingMode::Pick),
        ])
        ->create(['event_id' => $eventId]);

    return Registration::factory()->forType($type)->forRegistrant($registrantUserId)->create([
        'status' => RegistrationStatus::Submitted,
        'payment_status' => RegistrationPaymentStatus::Pending,
        'cart_hold_expires_at' => now()->addMinutes(30),
    ]);
}

/**
 * Makes the on-site adapter's resolution the moment a sweep cancels the
 * order: after the pay page's refusal check passed, before the start.
 */
function deferredFlowCancelOnStart(Order $order): void
{
    app()->bind(OnSiteSettlementAdapter::class, function () use ($order): OnSiteSettlementAdapter {
        Order::withoutBrandScope()->whereKey($order->id)->update(['status' => OrderStatus::Cancelled->value]);

        return new OnSiteSettlementAdapter(app(ActionDispatcher::class));
    });
}

it('takes an on-site cart order from checkout through booking to a confirmed, seated, admitted registration', function (): void {
    $brand = deferredFlowBrand();
    $this->activateModule('resources', $brand);
    [, $admin] = commerceOperator();
    $user = User::factory()->create();
    $account = SettlementAccount::factory()->onSite()->create();
    $registration = deferredFlowSeatedRegistration($brand, (string) $user->getKey());

    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) $user->getKey());
    CartLine::factory()->forCart($cart)->registration()->create([
        'ref_id' => $registration->id,
        'label' => 'Weekend Ticket',
        'unit_amount_net' => '50.00',
        'position' => 1,
    ]);

    $this->actingAs($user)->post('/cart/choose', ['account' => $account->id])->assertRedirect('/cart/confirm');
    $this->actingAs($user)->post('/cart/checkout', ['account' => $account->id])->assertRedirect();

    $order = Order::withoutBrandScope()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();
    expect($order->pendingDeferredPayment()?->provider)->toBe('on_site')
        ->and($registration->fresh()->settlement_deferred_via)->toBe('on_site')
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Submitted)
        ->and(ResourceClaim::withoutBrandScope()->where('registration_id', $registration->id)->count())->toBe(1)
        ->and(Admission::withoutBrandScope()->where('registration_id', $registration->id)->count())->toBe(0);

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/payment", commerceBookingPayload($order))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $registration->refresh();
    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($registration->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->payment_status)->toBe(RegistrationPaymentStatus::Paid)
        ->and(ResourceClaim::withoutBrandScope()->where('registration_id', $registration->id)->count())->toBe(1)
        ->and(Admission::withoutBrandScope()->where('registration_id', $registration->id)->count())->toBe(1);
});

it('answers a start the sweep overtook with the refusal, not an error', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->onSite()->create();
    $payer = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->create([
        'status' => OrderStatus::Pending,
        'settles_type' => 'registration',
        'settles_id' => $registrationId,
        'payer_user_id' => $payer->getKey(),
        'total_gross' => '119.00',
    ]);
    deferredFlowCancelOnStart($order);

    $this->actingAs($payer)
        ->post('/pay/registration/'.$registrationId.'/start', ['account' => $account->id])
        ->assertRedirect()
        ->assertSessionHasErrors(['account' => __('This order is no longer awaiting payment.')]);

    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->exists())->toBeFalse();
});

it('refuses a cart checkout whose order the sweep cancelled before the provider was called', function (): void {
    $brand = deferredFlowBrand();
    $user = User::factory()->create();
    $account = SettlementAccount::factory()->onSite()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) $user->getKey());
    CartLine::factory()->forCart($cart)->registration()->create(['unit_amount_net' => '50.00']);

    $cancel = function (Order $order): void {
        Order::withoutBrandScope()->whereKey($order->id)->update(['status' => OrderStatus::Cancelled->value]);
    };

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user), $cancel))
        ->toThrow(CartCheckoutRefusedException::class, 'This order is no longer awaiting payment.');

    $order = Order::withoutBrandScope()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();
    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->where('status', PaymentStatus::Pending)->exists())->toBeFalse();
});

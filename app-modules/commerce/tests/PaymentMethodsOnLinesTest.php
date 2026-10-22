<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Pricing\SettlementPaymentMethodCatalogue;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Identity\Models\User;
use Konventix\Platform\Data\PaymentMethodOptionData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Actions\UpdateRegistrationType;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Events\RegistrationSettlementRequested;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0091 point 5, D-COM-39 (#616): Commerce never reads the type, so the
 * payment methods it allows, its pre-selected default and its payment terms
 * arrive as scalars on `RegistrationSettlementRequested` and are snapshotted
 * on the cart line, then on the order line at checkout. Product lines carry
 * none; a null list is no narrowing. Nothing here acts on the list yet — the
 * offer is #618's — so every existing path behaves exactly as before.
 *
 * Also the Commerce side of `Platform\Pricing\PaymentMethodCatalogue`.
 *
 * Helper names prefixed `lineMethods*`: Pest helpers are process-global.
 */
function lineMethodsBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::query()->first() ?? Operator::factory()->create())->save();

    return $brand;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function lineMethodsPayload(Brand $brand, string $registrantUserId, array $overrides = []): array
{
    return [
        'registrationId' => (string) Str::ulid(),
        'registrationTypeId' => (string) Str::ulid(),
        'eventId' => (string) Str::ulid(),
        'brandId' => $brand->getKey(),
        'registrantUserId' => $registrantUserId,
        'settlement' => 'instant',
        'billingParty' => [
            'organization_name' => null,
            'recipient_name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'address_line' => 'Musterstraße 1',
            'postal_code' => '18439',
            'city' => 'Stralsund',
            'country_code' => 'DE',
            'vat_id' => null,
        ],
        'lines' => [['label' => 'Weekend pass', 'quantity' => 1, 'unit_amount_net' => '30.00', 'tax_class' => 'standard']],
        'priceDisplay' => 'gross',
        'termsDays' => 21,
        'requestedAt' => now()->toIso8601String(),
        'requestKey' => (string) Str::ulid(),
        ...$overrides,
    ];
}

function lineMethodsBilling(): SubmitRegistrationData
{
    return new SubmitRegistrationData(
        organizationName: 'Musterfirma GmbH',
        billingRecipientName: 'Erika Musterfrau',
        billingEmail: 'rechnung@musterfirma.example',
        billingAddressLine: 'Musterstraße 1',
        billingPostalCode: '18439',
        billingCity: 'Stralsund',
        billingCountryCode: 'DE',
        billingVatId: null,
    );
}

function lineMethodsCheckout(Cart $cart, User $payer): Order
{
    app(PlaceOrderFromCart::class)->handle(
        $cart,
        SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_NULL]),
        cartCheckoutReturnUrl(),
        cartCheckoutBillingParty($payer),
    );

    return Order::withoutBrandScope()->where('settles_type', 'cart')->sole();
}

it('binds the catalogue contract to Commerce and speaks the same keys as the settlement console', function (): void {
    expect(app(PaymentMethodCatalogue::class))->toBeInstanceOf(SettlementPaymentMethodCatalogue::class)
        // Platform holds the vocabulary both modules speak; a provider added
        // here must be added there.
        ->and(PaymentMethodKeys::ACCOUNTS)->toBe(SettlementProviders::CONNECTABLE);
});

it('lists every connectable provider and invoice, marking the ones the brand offers now', function (): void {
    $brand = lineMethodsBrand();

    SettlementAccount::factory()->bankTransfer()->create();
    // A disconnected row is not an offer.
    SettlementAccount::factory()->onSite()->disconnected()->create();

    $options = app(PaymentMethodCatalogue::class)->forBrand($brand->getKey());
    $byKey = collect($options)->keyBy(fn (PaymentMethodOptionData $option): string => $option->key);

    expect($byKey->keys()->all())->toBe(PaymentMethodKeys::ALL)
        ->and($byKey['bank_transfer']->connected)->toBeTrue()
        ->and($byKey['on_site']->connected)->toBeFalse()
        ->and($byKey['stripe']->connected)->toBeFalse()
        // Invoice is a route of the order, never an account.
        ->and($byKey['invoice']->connected)->toBeFalse()
        ->and($byKey['stripe']->label)->toBe('Stripe')
        ->and($byKey['invoice']->label)->toBe(__('Invoice'));
});

it('reads another brand by id from the console, which resolves no brand', function (): void {
    $brand = lineMethodsBrand();
    SettlementAccount::factory()->onSite()->create();

    $other = Brand::factory()->create();

    expect(collect(app(PaymentMethodCatalogue::class)->forBrand($other->getKey()))->contains(fn (PaymentMethodOptionData $option): bool => $option->connected))->toBeFalse()
        ->and(collect(app(PaymentMethodCatalogue::class)->forBrand($brand->getKey()))->firstWhere('key', 'on_site')?->connected)->toBeTrue();
});

it('snapshots the list, the default and the terms on the cart line and carries them to the order line', function (): void {
    $brand = lineMethodsBrand();
    $payer = User::factory()->create();

    event(new RegistrationSettlementRequested(...lineMethodsPayload($brand, (string) $payer->getKey(), [
        'paymentMethods' => ['stripe', 'bank_transfer', 'invoice'],
        'defaultPaymentMethod' => 'bank_transfer',
    ])));

    $line = CartLine::query()->where('kind', CartLineKind::Registration)->sole();

    expect($line->payment_methods)->toBe(['stripe', 'bank_transfer', 'invoice'])
        ->and($line->allowedPaymentMethods())->toBe(['stripe', 'bank_transfer', 'invoice'])
        ->and($line->default_payment_method)->toBe('bank_transfer')
        ->and($line->terms_days)->toBe(21);

    // A product beside it carries nothing: no narrowing.
    $variant = ProductVariant::factory()->for(Product::factory()->create(), 'product')->withCapacity(5)->create();
    $product = app(AddProductToCart::class)->handle($line->cart, $variant, 1);

    expect($product->payment_methods)->toBeNull()
        ->and($product->default_payment_method)->toBeNull()
        ->and($product->terms_days)->toBeNull()
        ->and($product->allowedPaymentMethods())->toBeNull();

    $order = lineMethodsCheckout($line->cart, $payer);

    $registrationLine = OrderLine::withoutBrandScope()->where('order_id', $order->getKey())->where('settles_kind', 'registration')->sole();
    $productLine = OrderLine::withoutBrandScope()->where('order_id', $order->getKey())->where('settles_kind', 'product')->sole();

    expect($registrationLine->payment_methods)->toBe(['stripe', 'bank_transfer', 'invoice'])
        ->and($registrationLine->allowedPaymentMethods())->toBe(['stripe', 'bank_transfer', 'invoice'])
        ->and($registrationLine->default_payment_method)->toBe('bank_transfer')
        ->and($registrationLine->terms_days)->toBe(21)
        ->and($productLine->payment_methods)->toBeNull()
        ->and($productLine->default_payment_method)->toBeNull()
        ->and($productLine->terms_days)->toBeNull();
});

it('stores no narrowing for a request without a list, and replays an old payload as today', function (array $overrides): void {
    $brand = lineMethodsBrand();
    $payer = User::factory()->create();

    event(new RegistrationSettlementRequested(...lineMethodsPayload($brand, (string) $payer->getKey(), $overrides)));

    $line = CartLine::query()->where('kind', CartLineKind::Registration)->sole();

    expect($line->payment_methods)->toBeNull()
        ->and($line->allowedPaymentMethods())->toBeNull()
        ->and($line->default_payment_method)->toBe($overrides['defaultPaymentMethod'] ?? null)
        ->and(Order::query()->count())->toBe(0);
})->with([
    // A payload queued before the fields existed names neither.
    'an old payload' => [[]],
    'null list, an account as default' => [['paymentMethods' => null, 'defaultPaymentMethod' => 'mollie']],
    'an empty list' => [['paymentMethods' => []]],
]);

it('keeps the direct order for an invoice-only type, its lines carrying no list', function (): void {
    // ADR-0080 point 2 holds for invoice-only types: the order and its
    // Rechnung are placed at once, and the invoice is the order's route
    // (ADR-0081 point 1) — its pay page offers what it offers today.
    $brand = lineMethodsBrand();
    $payer = User::factory()->create();
    Queue::fake();

    event(new RegistrationSettlementRequested(...lineMethodsPayload($brand, (string) $payer->getKey(), [
        'settlement' => 'invoice',
        'paymentMethods' => ['invoice'],
        'termsDays' => 30,
    ])));

    $order = Order::withoutBrandScope()->sole();

    expect($order->settles_type)->toBe('registration')
        ->and(CartLine::query()->count())->toBe(0)
        ->and(Invoice::withoutBrandScope()->where('order_id', $order->getKey())->sole()->due_on?->toDateString())
        ->toBe(now()->addDays(30)->toDateString())
        ->and(OrderLine::withoutBrandScope()->where('order_id', $order->getKey())->sole()->payment_methods)->toBeNull();
});

it('settles an existing type exactly as before the list: an instant type in the cart, an invoice type on a direct order', function (): void {
    $brand = lineMethodsBrand();
    Queue::fake();

    $instant = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced(unitAmountNet: '30.00')
        ->create();
    $invoice = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Invoice)
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->priced(unitAmountNet: '250.00')
        ->create(['terms_days' => 30]);

    app(SubmitRegistration::class)->handle($instant, (string) User::factory()->create()->getKey(), lineMethodsBilling());
    app(SubmitRegistration::class)->handle($invoice, (string) User::factory()->create()->getKey(), lineMethodsBilling());

    $cartLine = CartLine::query()->where('kind', CartLineKind::Registration)->sole();
    $direct = Order::withoutBrandScope()->where('settles_type', 'registration')->sole();

    expect($cartLine->payment_methods)->toBeNull()
        ->and($cartLine->default_payment_method)->toBeNull()
        ->and(Invoice::withoutBrandScope()->where('order_id', $direct->getKey())->exists())->toBeTrue()
        ->and(OrderLine::withoutBrandScope()->where('order_id', $direct->getKey())->sole()->payment_methods)->toBeNull();
});

it('reaches only the requests after a change to the type, never a line already in a cart', function (): void {
    $brand = lineMethodsBrand();

    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced(unitAmountNet: '30.00')
        ->paymentMethods(['stripe'], 'stripe')
        ->create();

    $first = User::factory()->create();
    app(SubmitRegistration::class)->handle($type, (string) $first->getKey(), lineMethodsBilling());

    // Sold, and still editable (D-REG-32): the organiser widens the list.
    app(UpdateRegistrationType::class)->handle($type, new RegistrationTypeData(
        ...[
            ...RegistrationTypeData::fromModel($type->load(['quotas', 'entryConditions']))->all(),
            'paymentMethods' => ['stripe', 'bank_transfer', 'invoice'],
            'defaultPaymentMethod' => 'invoice',
        ],
    ));

    $second = User::factory()->create();
    app(SubmitRegistration::class)->handle($type->refresh(), (string) $second->getKey(), lineMethodsBilling());

    $lineOf = fn (User $user): CartLine => CartLine::withoutBrandScope()
        ->where('kind', CartLineKind::Registration)
        ->whereIn('cart_id', Cart::withoutBrandScope()->where('payer_user_id', $user->getKey())->select('id'))
        ->sole();

    expect($type->settlement)->toBe(RegistrationSettlement::Instant)
        ->and($lineOf($first)->payment_methods)->toBe(['stripe'])
        ->and($lineOf($first)->default_payment_method)->toBe('stripe')
        ->and($lineOf($second)->payment_methods)->toBe(['stripe', 'bank_transfer', 'invoice'])
        ->and($lineOf($second)->default_payment_method)->toBe('invoice');
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Data\PaymentMethodOptionData;
use Konventix\Platform\Pricing\NoPaymentMethodCatalogue;
use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Registration\Actions\AmendRegistration;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Actions\RequestSettlementAgain;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Events\RegistrationSettlementRequested;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0091 points 1, 2 and 5 (D-REG-32, D-COM-39, #616): a ticket type
 * enables a list of payment methods — the brand's connectable providers plus
 * `invoice` — with a default of its own; `settlement` is derived from the
 * list on save; the list travels on `RegistrationSettlementRequested`.
 * Commerce's storage of it is `PaymentMethodsOnLinesTest` in Commerce.
 *
 * Helper names prefixed `payMethods*`: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */

/**
 * The editor's PUT/POST body for a paid type, with the given payment-method
 * fields on top.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function payMethodsForm(string $eventId, array $overrides = []): array
{
    return [
        'eventId' => $eventId,
        'name' => 'Weekend pass',
        'visibility' => 'public',
        'approval' => 'none',
        // "Paid" on the editor's axis is sent as `instant`; the list decides.
        'settlement' => 'instant',
        'confirmationGate' => 'on_payment',
        'termsDays' => 14,
        'grants' => [['kind' => 'admission', 'role' => 'visitor', 'quantity' => 1]],
        'priceDeclaration' => ['unitAmountNet' => '30.00', 'taxClass' => 'standard', 'display' => 'gross'],
        ...$overrides,
    ];
}

/**
 * @param  list<string>  $methods
 */
function payMethodsTypeData(string $eventId, RegistrationSettlement $settlement, array $methods = [], ?string $default = null): RegistrationTypeData
{
    $priced = $settlement->requestsSettlement();

    return new RegistrationTypeData(
        eventId: $eventId,
        name: 'Typed in code',
        visibility: RegistrationVisibility::Public,
        approval: RegistrationApproval::None,
        settlement: $settlement,
        confirmationGate: $priced ? ConfirmationGate::OnPayment : ConfirmationGate::OnSubmit,
        termsDays: 14,
        grants: [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)],
        priceDeclaration: $priced ? new PriceDeclarationData('30.00', TaxClass::Standard, PriceDisplay::Gross) : null,
        paymentMethods: $methods,
        defaultPaymentMethod: $default,
    );
}

function payMethodsBilling(): SubmitRegistrationData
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

/**
 * @param  list<string>  $methods
 */
function payMethodsInstantType(array $methods, ?string $default = null, ConfirmationGate $gate = ConfirmationGate::OnPayment): RegistrationType
{
    return RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate($gate)
        ->priced(unitAmountNet: '30.00')
        ->paymentMethods($methods, $default)
        ->create();
}

it('saves a list and a default, hands both back to the editor and keeps the type instant', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            ...payMethodsForm($eventId, [
                // Out of order on purpose: the type keeps `ALL` order.
                'paymentMethods' => ['bank_transfer', 'stripe'],
                'defaultPaymentMethod' => 'bank_transfer',
            ]),
        ])
        ->assertRedirect();

    $type = RegistrationType::withoutBrandScope()->where('name', 'Weekend pass')->sole();

    expect($type->settlement)->toBe(RegistrationSettlement::Instant)
        ->and($type->payment_methods)->toBe(['stripe', 'bank_transfer'])
        ->and($type->default_payment_method)->toBe('bank_transfer');

    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/registration-types/{$type->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('type.settlement', 'instant')
            ->where('type.paymentMethods', ['stripe', 'bank_transfer'])
            ->where('type.defaultPaymentMethod', 'bank_transfer')
            ->where('options.settlementAxis', ['free', 'paid', 'external'])
            // The picker: every connectable provider plus invoice, in that
            // order, from Commerce's catalogue — none connected here.
            ->where('paymentMethods', fn ($options): bool => collect($options)->pluck('key')->all() === PaymentMethodKeys::ALL
                && collect($options)->every(fn (array $option): bool => $option['connected'] === false)));
});

it('derives the settlement from the list: exactly invoice is an invoice type, anything else paid is instant', function (array $methods, RegistrationSettlement $expected): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            ...payMethodsForm($eventId, ['paymentMethods' => $methods, 'confirmationGate' => 'on_submit']),
        ])
        ->assertRedirect();

    $type = RegistrationType::withoutBrandScope()->where('name', 'Weekend pass')->sole();

    expect($type->settlement)->toBe($expected)
        ->and($type->payment_methods)->toBe($methods);
})->with([
    'invoice only' => [['invoice'], RegistrationSettlement::Invoice],
    'invoice among others' => [['stripe', 'invoice'], RegistrationSettlement::Instant],
    'one account' => [['on_site'], RegistrationSettlement::Instant],
    'no list: every account' => [[], RegistrationSettlement::Instant],
]);

it('turns an invoice type back into a cart type when another method is ticked, before anyone registered', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->invoiceSettled()->create(['event_id' => $eventId]);

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", payMethodsForm($eventId, [
            'approval' => 'required',
            'confirmationGate' => 'on_approval',
            'settlement' => 'instant',
            'paymentMethods' => ['invoice', 'mollie'],
        ]))
        ->assertRedirect();

    expect($type->refresh()->settlement)->toBe(RegistrationSettlement::Instant)
        ->and($type->payment_methods)->toBe(['mollie', 'invoice']);
});

it('keeps every caller that sends no list creating the type it always created', function (RegistrationSettlement $settlement, array $stored): void {
    // The seeders, the import and the token API name a settlement and no
    // list: `invoice` stays "invoice only", `instant` every account.
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);

    $type = app(CreateRegistrationType::class)->handle($brand->getKey(), payMethodsTypeData($eventId, $settlement));

    expect($type->settlement)->toBe($settlement)
        ->and($type->payment_methods)->toBe($stored)
        ->and($type->default_payment_method)->toBeNull();
})->with([
    'invoice' => [RegistrationSettlement::Invoice, ['invoice']],
    'instant' => [RegistrationSettlement::Instant, []],
    'free' => [RegistrationSettlement::Free, []],
    'external' => [RegistrationSettlement::External, []],
]);

it('stores no methods and no default for a type nobody pays through the platform', function (RegistrationSettlement $settlement): void {
    // The editor hides the picker for free and external; what the form
    // still holds is not a choice.
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);

    $type = app(CreateRegistrationType::class)->handle(
        $brand->getKey(),
        payMethodsTypeData($eventId, $settlement, ['stripe', 'invoice'], 'stripe'),
    );

    expect($type->settlement)->toBe($settlement)
        ->and($type->payment_methods)->toBe([])
        ->and($type->default_payment_method)->toBeNull()
        ->and($type->allowedPaymentMethods())->toBe([]);
})->with([
    'free' => RegistrationSettlement::Free,
    'external' => RegistrationSettlement::External,
]);

it('refuses a method outside the vocabulary, a repeated one and a default the list does not allow', function (array $overrides, string $field): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            ...payMethodsForm($eventId, $overrides),
        ])
        ->assertSessionHasErrors($field);

    expect(RegistrationType::withoutBrandScope()->where('name', 'Weekend pass')->exists())->toBeFalse();
})->with([
    // `manual` is a person's console booking, never a payer's option.
    'manual' => [['paymentMethods' => ['manual']], 'paymentMethods.0'],
    'unknown' => [['paymentMethods' => ['paypal']], 'paymentMethods.0'],
    'twice' => [['paymentMethods' => ['stripe', 'stripe']], 'paymentMethods.0'],
    'default not in the list' => [['paymentMethods' => ['stripe'], 'defaultPaymentMethod' => 'mollie'], 'defaultPaymentMethod'],
    'default unknown' => [['defaultPaymentMethod' => 'paypal'], 'defaultPaymentMethod'],
    // An empty list allows the accounts, never invoice.
    'invoice default without a list' => [['paymentMethods' => [], 'defaultPaymentMethod' => 'invoice'], 'defaultPaymentMethod'],
]);

it('accepts an account as the default of a type without a list, and invoice as the default of a list that has it', function (array $methods, string $default): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);

    $type = app(CreateRegistrationType::class)->handle(
        $brand->getKey(),
        payMethodsTypeData($eventId, RegistrationSettlement::Instant, $methods, $default),
    );

    expect($type->default_payment_method)->toBe($default);
})->with([
    'account, no list' => [[], 'unzer'],
    'invoice among others' => [['stripe', 'invoice'], 'invoice'],
]);

it('keeps the list and the default editable after the type has sold', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = payMethodsInstantType(['stripe']);
    $type->forceFill(['event_id' => $eventId])->save();
    Registration::factory()->forType($type)->create();

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", payMethodsForm($eventId, [
            'name' => $type->name,
            'visibility' => $type->visibility->value,
            'termsDays' => $type->terms_days,
            'grants' => array_values($type->grants->toArray()),
            'priceDeclaration' => $type->price_declaration?->toArray(),
            'paymentMethods' => ['stripe', 'bank_transfer', 'invoice'],
            'defaultPaymentMethod' => 'invoice',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($type->refresh()->payment_methods)->toBe(['stripe', 'bank_transfer', 'invoice'])
        ->and($type->default_payment_method)->toBe('invoice')
        ->and($type->settlement)->toBe(RegistrationSettlement::Instant);
});

it('refuses, once sold, a list that would switch between invoice only and a cart type', function (array $from, array $to): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()
        ->settlement($from === ['invoice'] ? RegistrationSettlement::Invoice : RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->priced(unitAmountNet: '30.00')
        ->paymentMethods($from)
        ->create(['event_id' => $eventId]);
    Registration::factory()->forType($type)->create();

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", payMethodsForm($eventId, [
            'name' => $type->name,
            'visibility' => $type->visibility->value,
            'confirmationGate' => 'on_submit',
            'termsDays' => $type->terms_days,
            'grants' => array_values($type->grants->toArray()),
            'priceDeclaration' => $type->price_declaration?->toArray(),
            'paymentMethods' => $to,
        ]))
        // Pointed at the list, not at a settlement select that never moved.
        ->assertSessionHasErrors('paymentMethods')
        ->assertSessionDoesntHaveErrors('settlement');

    expect($type->refresh()->payment_methods)->toBe($from);
})->with([
    'cart type to invoice only' => [['stripe'], ['invoice']],
    'invoice only to a cart type' => [['invoice'], ['invoice', 'stripe']],
]);

it('sends the list and the default on the settlement request, and null for a type without a list', function (array $methods, ?string $default, ?array $sent): void {
    $this->withBrand();

    $type = payMethodsInstantType($methods, $default);

    Event::fake([RegistrationSettlementRequested::class]);

    app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), payMethodsBilling());

    Event::assertDispatched(RegistrationSettlementRequested::class, fn (RegistrationSettlementRequested $event): bool => $event->settlement === 'instant'
        && $event->paymentMethods === $sent
        && $event->defaultPaymentMethod === $default);
})->with([
    'a list and a default' => [['stripe', 'bank_transfer'], 'bank_transfer', ['stripe', 'bank_transfer']],
    // An empty list never travels: null is "no narrowing".
    'no list' => [[], null, null],
    'no list, an account as default' => [[], 'mollie', null],
]);

it('sends invoice only for an invoice type and keeps its billing party on the form', function (): void {
    $this->withBrand();

    $type = RegistrationType::factory()->invoiceSettled()->create();

    // A row that names no list still reads as invoice only, as its
    // settlement means.
    $bare = RegistrationType::factory()->priced()->create(['settlement' => RegistrationSettlement::Invoice]);

    expect($type->payment_methods)->toBe(['invoice'])
        ->and($bare->payment_methods)->toBe([])
        ->and($bare->allowedPaymentMethods())->toBe(['invoice']);

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), new SubmitRegistrationData(
        organizationName: null,
        billingRecipientName: null,
        billingEmail: null,
    )))->toThrow(ValidationException::class);

    Event::fake([RegistrationSettlementRequested::class]);

    $registration = app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), payMethodsBilling());
    app(ApproveRegistration::class)->handle($registration, (string) Str::ulid());

    Event::assertDispatched(RegistrationSettlementRequested::class, fn (RegistrationSettlementRequested $event): bool => $event->settlement === 'invoice'
        && $event->paymentMethods === ['invoice']
        && $event->termsDays === 30);
});

it('takes the list off the type on confirmation, amendment and "Pay now" too', function (): void {
    $this->withBrand();

    $type = RegistrationType::factory()
        ->requiringApproval()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnApproval)
        ->priced(unitAmountNet: '30.00')
        ->paymentMethods(['mollie', 'on_site'], 'on_site')
        ->create();

    Event::fake([RegistrationSettlementRequested::class]);

    // Confirmation after approval.
    $registration = app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), payMethodsBilling());
    app(ApproveRegistration::class)->handle($registration, (string) Str::ulid());

    // A priced amendment, after the organiser narrowed the list.
    $type->forceFill(['payment_methods' => ['on_site'], 'default_payment_method' => null])->save();
    app(AmendRegistration::class)->handle(
        registration: $registration->refresh(),
        grants: [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)],
        lines: [['label' => 'Extra pass', 'quantity' => 1, 'unit_amount_net' => '30.00', 'tax_class' => 'standard']],
    );

    // "Pay now" on a lapsed payable, after the list was cleared again.
    $type->forceFill(['payment_methods' => [], 'default_payment_method' => 'stripe'])->save();
    $registration->refresh()->forceFill(['payable_lapsed_at' => now()->subHour(), 'payment_status' => PaymentStatus::Pending])->save();
    expect($registration->status)->toBe(RegistrationStatus::Confirmed);
    app(RequestSettlementAgain::class)->handle($registration);

    $sent = Event::dispatched(RegistrationSettlementRequested::class)
        ->map(fn (array $call): array => [$call[0]->paymentMethods, $call[0]->defaultPaymentMethod, $call[0]->payAgain])
        ->all();

    // Each request snapshots the type as it stood: the list is not frozen.
    expect($sent)->toBe([
        [['mollie', 'on_site'], 'on_site', false],
        [['on_site'], null, false],
        [null, 'stripe', true],
    ]);
});

it('gives every existing invoice type invoice only and every other type an empty list', function (): void {
    $this->withBrand();

    $invoice = RegistrationType::factory()->invoiceSettled()->create();
    $instant = RegistrationType::factory()->settlement(RegistrationSettlement::Instant)->priced()->create();
    $free = RegistrationType::factory()->create();

    $migration = require __DIR__.'/../database/migrations/2026_11_02_616000_add_payment_methods_to_registration_types_table.php';
    $migration->down();
    $migration->up();

    $stored = DB::table('registration_types')->pluck('payment_methods', 'id')
        ->map(fn (string $json): array => json_decode($json, true))
        ->all();

    expect($stored[$invoice->id])->toBe(['invoice'])
        ->and($stored[$instant->id])->toBe([])
        ->and($stored[$free->id])->toBe([])
        ->and(DB::table('registration_types')->whereNotNull('default_payment_method')->exists())->toBeFalse()
        // Nothing else changes for an existing type.
        ->and($invoice->refresh()->settlement)->toBe(RegistrationSettlement::Invoice)
        ->and($instant->refresh()->settlement)->toBe(RegistrationSettlement::Instant);
});

it('offers the bare keys, none connected, when nothing binds the catalogue', function (): void {
    $options = (new NoPaymentMethodCatalogue)->forBrand('any-brand');

    expect(array_map(fn (PaymentMethodOptionData $option): string => $option->key, $options))->toBe(PaymentMethodKeys::ALL)
        ->and(array_map(fn (PaymentMethodOptionData $option): string => $option->label, $options))->toBe(PaymentMethodKeys::ALL)
        ->and(collect($options)->contains(fn (PaymentMethodOptionData $option): bool => $option->connected))->toBeFalse();
});

it('still opens the editor with the default catalogue bound', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = payMethodsInstantType(['invoice', 'stripe']);
    $type->forceFill(['event_id' => $eventId])->save();

    app()->offsetUnset(PaymentMethodCatalogue::class);
    app()->singleton(PaymentMethodCatalogue::class, NoPaymentMethodCatalogue::class);

    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/registration-types/{$type->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('type.paymentMethods', ['stripe', 'invoice'])
            ->has('paymentMethods', count(PaymentMethodKeys::ALL)));
});

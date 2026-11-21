<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Models\Event as EventModel;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Actions\AmendRegistration;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Actions\UpdateRegistrationType;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Events\RegistrationSettlementRequested;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\PublicOffers;

/**
 * #823: the Abendkasse as a phase of one registration type — from
 * `door_starts_at` on, a fresh booking pays a fee per unit on top of the price
 * and sees only the door's payment methods. The clock is frozen with
 * `travelTo()`; the settlement request is the one Commerce reads, so the
 * assertions are on its lines and its methods.
 *
 * Helper names prefixed `door*`: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
const DOOR_START = '2027-11-20 20:00:00';

/**
 * A priced cart type with a door phase starting at DOOR_START: 45,00 net, a
 * 10,00 fee, Stripe and on-site normally, on-site only at the door.
 *
 * @param  list<string>  $methods
 * @param  list<string>  $doorMethods
 */
function doorType(ConfirmationGate $gate = ConfirmationGate::OnPayment, array $methods = ['stripe', 'on_site'], array $doorMethods = ['on_site'], ?string $default = 'stripe'): RegistrationType
{
    return RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate($gate)
        ->priced(unitAmountNet: '45.00')
        ->paymentMethods($methods, $default)
        ->doorPhase(DOOR_START, '10.00', $doorMethods)
        ->create(['name' => 'Standard', 'max_quantity_per_registration' => 5]);
}

/**
 * Submits as a fresh buyer and returns what Commerce is asked to settle.
 */
function doorSettlementOf(RegistrationType $type, int $quantity = 1): RegistrationSettlementRequested
{
    Event::fake([RegistrationSettlementRequested::class]);

    app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), quantitySubmission($quantity));

    $dispatched = Event::dispatched(RegistrationSettlementRequested::class);
    expect($dispatched)->toHaveCount(1);

    return $dispatched->first()[0];
}

it('keeps the price, the label and the methods before the door phase starts', function (): void {
    $this->withBrand();
    $this->travelTo('2027-11-20 19:59:59');

    $type = doorType();
    $request = doorSettlementOf($type);

    expect($type->inDoorPhase())->toBeFalse()
        ->and($request->lines)->toHaveCount(1)
        ->and($request->lines[0]['unit_amount_net'])->toBe('45.00')
        ->and($request->lines[0]['label'])->toBe('Standard')
        ->and($request->paymentMethods)->toBe(['stripe', 'on_site'])
        ->and($request->defaultPaymentMethod)->toBe('stripe');
});

it('adds the fee to the one line, names it in the label and switches the methods from the start', function (): void {
    $this->withBrand();
    app()->setLocale('de');
    $this->travelTo(DOOR_START);

    $type = doorType();
    $request = doorSettlementOf($type, quantity: 2);

    expect($type->inDoorPhase())->toBeTrue()
        // One line, per unit: Commerce multiplies, and folds the registration
        // into one cart line labelled with this first line.
        ->and($request->lines)->toHaveCount(1)
        ->and($request->lines[0]['unit_amount_net'])->toBe('55.00')
        ->and($request->lines[0]['quantity'])->toBe(2)
        ->and($request->lines[0]['tax_class'])->toBe('standard')
        ->and($request->lines[0]['label'])->toStartWith('Standard (inkl. 10,00')
        ->and($request->lines[0]['label'])->toEndWith('€ Abendkassen-Gebühr)')
        ->and($request->paymentMethods)->toBe(['on_site'])
        // The default is not one of the door's methods: the brand's default.
        ->and($request->defaultPaymentMethod)->toBeNull();
});

it('adds the fee on an on_submit gate too, where the confirmation requests the settlement', function (): void {
    $this->withBrand();
    app()->setLocale('de');
    $this->travelTo('2027-11-20 22:00:00');

    $request = doorSettlementOf(doorType(ConfirmationGate::OnSubmit));

    expect($request->lines[0]['unit_amount_net'])->toBe('55.00')
        ->and($request->lines[0]['label'])->toContain('Abendkassen-Gebühr')
        ->and($request->paymentMethods)->toBe(['on_site']);
});

it('keeps the type\'s methods in the phase when the door list is empty, and a default the list holds', function (): void {
    $this->withBrand();
    $this->travelTo(DOOR_START);

    $keeps = doorType(doorMethods: []);
    $holds = doorType(doorMethods: ['stripe', 'on_site']);

    expect($keeps->paymentMethodsAt())->toBe(['stripe', 'on_site'])
        ->and($keeps->defaultPaymentMethodAt())->toBe('stripe')
        ->and($holds->paymentMethodsAt())->toBe(['stripe', 'on_site'])
        ->and($holds->defaultPaymentMethodAt())->toBe('stripe')
        // The type's own list is untouched by the phase: the editor reads it.
        ->and(doorType()->allowedPaymentMethods())->toBe(['stripe', 'on_site']);
});

it('does not change a free type or a type without a door fee', function (): void {
    $this->withBrand();
    $this->travelTo('2027-11-21 12:00:00');

    $onlyMethods = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced(unitAmountNet: '45.00')
        ->doorPhase(DOOR_START, null, ['on_site'])
        ->create();
    $request = doorSettlementOf($onlyMethods);

    expect($request->lines[0]['unit_amount_net'])->toBe('45.00')
        ->and($request->lines[0]['label'])->toBe($onlyMethods->name)
        ->and($request->paymentMethods)->toBe(['on_site']);

    $free = RegistrationType::factory()->doorPhase(DOOR_START, '10.00')->create();

    expect($free->unitAmountNetAt('0.00'))->toBe('10.00')
        ->and($free->price_declaration)->toBeNull();
});

it('prices neither an approval, an amendment nor a waitlist conversion with the fee', function (): void {
    $this->withBrand();
    $this->travelTo('2027-11-20 18:00:00');

    // Joined the queue before the phase, converted after it: the promised price.
    $quota = Quota::factory()->withCapacity(1)->create();
    $queued = doorType();
    $queued->quotas()->attach($quota);
    $user = User::factory()->create();
    $entry = app(JoinWaitlist::class)->handle($queued, (string) $user->id, quantitySubmission(1));

    expect($entry->price_declaration->unitAmountNet)->toBe('45.00');

    $this->travelTo('2027-11-20 21:00:00');
    Event::fake([RegistrationSettlementRequested::class]);

    app(SubmitRegistration::class)->handle($queued, (string) $user->id, quantitySubmission(1), null, $entry);
    $converted = Event::dispatched(RegistrationSettlementRequested::class)->first()[0];

    expect($converted->lines[0]['unit_amount_net'])->toBe('45.00')
        ->and($converted->lines[0]['label'])->toBe('Standard')
        ->and($converted->paymentMethods)->toBe(['stripe', 'on_site']);

    // Confirmation after an approval: the type's normal terms.
    $approval = RegistrationType::factory()
        ->requiringApproval()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnApproval)
        ->priced(unitAmountNet: '45.00')
        ->doorPhase(DOOR_START, '10.00', ['on_site'])
        ->create();
    $pending = app(SubmitRegistration::class)->handle($approval, (string) Str::ulid(), emptySubmission());
    app(ApproveRegistration::class)->handle($pending, (string) Str::ulid());
    $approved = Event::dispatched(RegistrationSettlementRequested::class)->last()[0];

    expect($approved->lines[0]['unit_amount_net'])->toBe('45.00')
        ->and($approved->paymentMethods)->toBeNull();

    // A priced amendment carries its own lines.
    app(AmendRegistration::class)->handle(
        registration: $pending->refresh(),
        grants: [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)],
        lines: [['label' => 'Extra pass', 'quantity' => 1, 'unit_amount_net' => '30.00', 'tax_class' => 'standard']],
    );
    $amended = Event::dispatched(RegistrationSettlementRequested::class)->last()[0];

    expect($amended->lines[0]['label'])->toBe('Extra pass')
        ->and($amended->lines[0]['unit_amount_net'])->toBe('30.00');
});

it('pins the price a buyer saw in the phase when they queue, and never adds the fee again', function (): void {
    $this->withBrand();
    $this->travelTo('2027-11-20 21:00:00');

    $quota = Quota::factory()->withCapacity(1)->create();
    $type = doorType();
    $type->quotas()->attach($quota);
    $user = User::factory()->create();

    $entry = app(JoinWaitlist::class)->handle($type, (string) $user->id, quantitySubmission(1));

    expect($entry->price_declaration->unitAmountNet)->toBe('55.00');

    Event::fake([RegistrationSettlementRequested::class]);
    app(SubmitRegistration::class)->handle($type, (string) $user->id, quantitySubmission(1), null, $entry);

    expect(Event::dispatched(RegistrationSettlementRequested::class)->first()[0]->lines[0]['unit_amount_net'])->toBe('55.00');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function doorTypeData(string $eventId, RegistrationSettlement $settlement = RegistrationSettlement::Instant, array $overrides = []): RegistrationTypeData
{
    $priced = $settlement->requestsSettlement();

    return RegistrationTypeData::from([
        'eventId' => $eventId,
        'name' => 'Standard',
        'visibility' => 'public',
        'approval' => 'none',
        'settlement' => $settlement->value,
        'confirmationGate' => $priced ? 'on_payment' : 'on_submit',
        'termsDays' => 14,
        'grants' => [],
        'priceDeclaration' => $priced ? ['unitAmountNet' => '45.00', 'taxClass' => 'standard', 'display' => 'gross'] : null,
        ...$overrides,
    ]);
}

/**
 * The editor's body for a paid type, with the given fields on top.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function doorForm(string $eventId, array $overrides = []): array
{
    return [
        'eventId' => $eventId,
        'name' => 'Weekend pass',
        'visibility' => 'public',
        'approval' => 'none',
        'settlement' => 'instant',
        'confirmationGate' => 'on_payment',
        'termsDays' => 14,
        'grants' => [['kind' => 'admission', 'role' => 'visitor', 'quantity' => 1]],
        'priceDeclaration' => ['unitAmountNet' => '30.00', 'taxClass' => 'standard', 'display' => 'gross'],
        ...$overrides,
    ];
}

it('stores the door phase and normalises its start to UTC', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);

    $type = app(CreateRegistrationType::class)->handle($brand->getKey(), doorTypeData($eventId, overrides: [
        'doorStartsAt' => '2027-11-20T21:00:00+01:00',
        'doorFeeNet' => '10',
        // Out of order on purpose: the type keeps the vocabulary's order.
        'doorPaymentMethods' => ['on_site', 'stripe'],
    ]));

    expect($type->door_starts_at->toIso8601String())->toBe('2027-11-20T20:00:00+00:00')
        ->and($type->door_fee_net)->toBe('10.00')
        ->and($type->door_payment_methods)->toBe(['stripe', 'on_site']);

    $cleared = app(UpdateRegistrationType::class)->handle($type, doorTypeData($eventId, overrides: ['doorStartsAt' => null, 'doorFeeNet' => null]));

    expect($cleared->door_starts_at)->toBeNull()
        ->and($cleared->door_fee_net)->toBeNull()
        ->and($cleared->door_payment_methods)->toBe([]);
});

it('refuses an inconsistent door phase', function (array $overrides, string $field, RegistrationSettlement $settlement = RegistrationSettlement::Instant): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);

    expect(fn () => app(CreateRegistrationType::class)->handle($brand->getKey(), doorTypeData($eventId, $settlement, $overrides)))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));
})->with([
    'a fee on a free type' => [['doorStartsAt' => DOOR_START, 'doorFeeNet' => '10.00'], 'doorFeeNet', RegistrationSettlement::Free],
    'door methods on a free type' => [['doorPaymentMethods' => ['on_site']], 'doorPaymentMethods', RegistrationSettlement::Free],
    'invoice as a door method' => [['doorPaymentMethods' => ['invoice']], 'doorPaymentMethods'],
    'door methods on an invoice-only type' => [['paymentMethods' => ['invoice'], 'doorPaymentMethods' => ['on_site']], 'doorPaymentMethods'],
    'a start after the sales end' => [['salesEnd' => '2027-11-20T19:00:00Z', 'doorStartsAt' => '2027-11-20T20:00:00Z'], 'doorStartsAt'],
    'a start at the sales end' => [['salesEnd' => '2027-11-20T20:00:00Z', 'doorStartsAt' => '2027-11-20T20:00:00Z'], 'doorStartsAt'],
]);

it('refuses a malformed fee, a negative one and an unknown method through the form rules', function (array $overrides, string $field): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            ...doorForm($eventId, $overrides),
        ])
        ->assertSessionHasErrors($field);

    expect(RegistrationType::withoutBrandScope()->where('name', 'Weekend pass')->exists())->toBeFalse();
})->with([
    'negative' => [['doorFeeNet' => '-1.00'], 'doorFeeNet'],
    'three decimals' => [['doorFeeNet' => '1.005'], 'doorFeeNet'],
    'text' => [['doorFeeNet' => 'ten'], 'doorFeeNet'],
    'unknown method' => [['doorPaymentMethods' => ['paypal']], 'doorPaymentMethods.0'],
    'repeated method' => [['doorPaymentMethods' => ['stripe', 'stripe']], 'doorPaymentMethods.0'],
    'not a date' => [['doorStartsAt' => 'tonight'], 'doorStartsAt'],
]);

it('saves the door phase from the console editor and hands it back', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            ...doorForm($eventId, [
                'doorStartsAt' => '2027-11-20T20:00:00+00:00',
                'doorFeeNet' => '10.00',
                'doorPaymentMethods' => ['on_site'],
            ]),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $type = RegistrationType::withoutBrandScope()->where('name', 'Weekend pass')->sole();

    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/registration-types/{$type->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('type.doorStartsAt', '2027-11-20T20:00:00+00:00')
            ->where('type.doorFeeNet', '10.00')
            ->where('type.doorPaymentMethods', ['on_site'])
            // The editor still shows the type's own list, not the phase's.
            ->where('type.paymentMethods', []));
});

it('keeps the door phase editable after the type has sold', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = doorType(methods: ['stripe'], doorMethods: []);
    $type->forceFill(['event_id' => $eventId])->save();
    Registration::factory()->forType($type)->create();

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", doorForm($eventId, [
            'name' => $type->name,
            'visibility' => $type->visibility->value,
            'termsDays' => $type->terms_days,
            'grants' => array_values($type->grants->toArray()),
            'priceDeclaration' => $type->price_declaration?->toArray(),
            'paymentMethods' => ['stripe'],
            'doorStartsAt' => '2027-11-20T20:00:00Z',
            'doorFeeNet' => '5.50',
        ]))
        ->assertSessionHasNoErrors();

    expect($type->refresh()->door_fee_net)->toBe('5.50');
});

it('prints the door phase on the offers and includes the fee from its start', function (): void {
    $this->withBrand();
    $event = EventModel::factory()->published()->create();

    RegistrationType::factory()->forEvent($event->getKey())
        ->settlement(RegistrationSettlement::Instant)
        ->priced(unitAmountNet: '45.00', taxClass: TaxClass::Standard, display: PriceDisplay::Net)
        ->doorPhase(DOOR_START, '10.00', ['on_site'])
        ->create(['name' => 'Standard']);

    $this->travelTo('2027-11-20 19:55:00');
    [$before] = PublicOffers::forEvent($event->getKey());

    expect($before->door?->inPhase)->toBeFalse()
        ->and($before->door->feeNet)->toBe('10.00')
        ->and($before->door->startsAt)->toBe('2027-11-20T20:00:00+00:00')
        ->and($before->price->unitAmountNet)->toBe('45.00')
        ->and($before->endPrice?->unitAmountNet)->toBe('45.00')
        ->and($before->door->feeEndPrice?->unitAmountNet)->toBe('10.00');

    // The cached landing rendering flips on the start, not ten minutes later.
    expect(PublicOffers::ttlForEvent($event->getKey(), 600))->toBe(300);

    $this->travelTo(DOOR_START);
    [$during] = PublicOffers::forEvent($event->getKey());

    expect($during->door?->inPhase)->toBeTrue()
        ->and($during->price->unitAmountNet)->toBe('55.00')
        ->and($during->endPrice?->unitAmountNet)->toBe('55.00')
        ->and($during->door->feeEndPrice?->unitAmountNet)->toBe('10.00');
});

it('carries no door block for a type without a door fee', function (): void {
    $this->withBrand();
    $event = EventModel::factory()->published()->create();
    RegistrationType::factory()->forEvent($event->getKey())->priced()->create();

    [$offer] = PublicOffers::forEvent($event->getKey());

    expect($offer->door)->toBeNull();
});

it('serves the landing cache the price of the moment and expires it on the start', function (): void {
    $brand = $this->withBrand();
    $event = EventModel::factory()->published()->create();
    RegistrationType::factory()->forEvent($event->getKey())
        ->settlement(RegistrationSettlement::Instant)
        ->priced(unitAmountNet: '45.00')
        ->doorPhase(DOOR_START, '10.00')
        ->create();

    $this->travelTo('2027-11-20 19:59:00');
    expect(PublicOffers::cachedForEvent($brand->id, $event->getKey())[0]['price']['unitAmountNet'])->toBe('45.00');

    $this->travelTo('2027-11-20 20:00:01');
    expect(PublicOffers::cachedForEvent($brand->id, $event->getKey())[0]['price']['unitAmountNet'])->toBe('55.00');
});

it('shows the registration form the effective price and the door block', function (): void {
    $this->withBrand();
    $type = doorType();

    $this->travelTo('2027-11-20 19:00:00');
    $this->actingAs(User::factory()->create())
        ->get("/events/{$type->event_id}/register/{$type->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('price.unitAmountNet', '45.00')
            ->where('door.inPhase', false)
            ->where('door.feeNet', '10.00'));

    $this->travelTo('2027-11-20 20:30:00');
    $this->actingAs(User::factory()->create())
        ->get("/events/{$type->event_id}/register/{$type->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('price.unitAmountNet', '55.00')
            ->where('door.inPhase', true));
});

/**
 * The brand, the event and a token that manages types, the way
 * `RegistrationTypeApiTest` builds them.
 *
 * @return array{0: string, 1: string} token secret, event id
 */
function doorApiFixture(): array
{
    [$operator, , $secret] = apiTokenFor(['platform.import-data', 'registration.manage-registration-types', 'registration.view-registrations']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId, brandId: $brand->id, slug: 'sx31', name: 'SX31',
        startsAt: '2027-11-19 18:00:00', endsAt: '2027-11-21 14:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
    ));

    return [$secret, $eventId];
}

it('reads and writes the door phase over the token API', function (): void {
    [$secret, $eventId] = doorApiFixture();
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced(unitAmountNet: '45.00')
        ->create(['event_id' => $eventId, 'name' => 'Standard']);

    $body = [
        ...RegistrationTypeData::fromModel($type)->toArray(),
        'doorStartsAt' => '2027-11-20T20:00:00Z',
        'doorFeeNet' => '10.00',
        'doorPaymentMethods' => ['on_site'],
    ];

    $this->putJson(apiUrl('brands/sxlan/registration-types/'.$type->id), $body, apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.doorStartsAt', '2027-11-20T20:00:00+00:00')
        ->assertJsonPath('data.doorFeeNet', '10.00')
        ->assertJsonPath('data.doorPaymentMethods', ['on_site']);

    $this->getJson(apiUrl('brands/sxlan/events/slug:sx31/registration-types'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.0.doorStartsAt', '2027-11-20T20:00:00+00:00')
        ->assertJsonPath('data.0.doorFeeNet', '10.00')
        ->assertJsonPath('data.0.doorPaymentMethods', ['on_site']);

    // The fields round-trip: what the API answers is what the editor shows.
    expect(RegistrationTypeData::fromModel($type->fresh())->doorFeeNet)->toBe('10.00');

    $this->putJson(apiUrl('brands/sxlan/registration-types/'.$type->id), [...$body, 'doorFeeNet' => '-5'], apiHeaders($secret))
        ->assertStatus(422);
});

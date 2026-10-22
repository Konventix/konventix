<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Registration\Actions\ConfirmRegistration;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Actions\UpdateRegistrationType;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * The row grant (#611, ADR-0090, row tickets design §5.1–§5.2; D-REG-27,
 * D-REG-29, D-REG-31): a seating grant with a row size range books one whole
 * row for the type's admissions. The guards run at create and update, and
 * each refusal names the field the organiser fixes.
 *
 * Helpers prefixed `rowGrant`: Pest helpers are process-global
 * (.ai/rules/tests.md); used by this file only.
 */
function rowGrantSeating(int $min = 6, int $max = 10, SeatingMode $mode = SeatingMode::Pick, int $quantity = 1, ?int $maxSeats = null): GrantData
{
    return new GrantData(
        kind: GrantKind::Seating,
        role: 'row',
        quantity: $quantity,
        resourceTypeIds: [(string) Str::ulid()],
        seatingMode: $mode,
        rowSeatsMin: $min,
        rowSeatsMax: $maxSeats ?? $max,
    );
}

/**
 * @param  list<GrantData>|null  $grants
 * @param  list<string>  $paymentMethods
 */
function rowGrantTypeData(
    ?array $grants = null,
    RegistrationSettlement $settlement = RegistrationSettlement::Free,
    RegistrationApproval $approval = RegistrationApproval::None,
    ?int $maxQuantityPerRegistration = null,
    string $name = 'Clan row',
    array $paymentMethods = [],
    ?string $defaultPaymentMethod = null,
): RegistrationTypeData {
    $priced = $settlement->requestsSettlement();

    return new RegistrationTypeData(
        eventId: (string) Str::ulid(),
        name: $name,
        visibility: RegistrationVisibility::Public,
        approval: $approval,
        settlement: $settlement,
        confirmationGate: match (true) {
            $approval === RegistrationApproval::Required => ConfirmationGate::OnApproval,
            $settlement === RegistrationSettlement::Instant => ConfirmationGate::OnPayment,
            default => ConfirmationGate::OnSubmit,
        },
        termsDays: $settlement === RegistrationSettlement::Invoice ? 14 : 0,
        maxQuantityPerRegistration: $maxQuantityPerRegistration,
        grants: $grants ?? [
            new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6),
            rowGrantSeating(),
        ],
        priceDeclaration: $priced
            ? new PriceDeclarationData(unitAmountNet: '120.00', taxClass: TaxClass::Standard, display: PriceDisplay::Gross)
            : null,
        paymentMethods: $paymentMethods,
        defaultPaymentMethod: $defaultPaymentMethod,
    );
}

/**
 * @return array<string, array<int, string>>
 */
function rowGrantErrors(Closure $attempt): array
{
    try {
        $attempt();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    throw new RuntimeException('Expected a ValidationException and got none.');
}

it('creates a row type of six people and a row of six to ten seats', function (): void {
    $brand = $this->withBrand();

    $type = app(CreateRegistrationType::class)->handle($brand->id, rowGrantTypeData());

    $grant = $type->fresh()->rowGrant();

    expect($grant)->not->toBeNull()
        ->and($grant->rowSeatsMin)->toBe(6)
        ->and($grant->rowSeatsMax)->toBe(10)
        ->and($grant->seatingMode)->toBe(SeatingMode::Pick)
        ->and($type->fresh()->isRowTicket())->toBeTrue()
        ->and($type->fresh()->admissionsPerUnit())->toBe(6);
});

it('allows a row grant on every settlement but external, with or without approval', function (RegistrationSettlement $settlement, RegistrationApproval $approval): void {
    $brand = $this->withBrand();

    $type = app(CreateRegistrationType::class)->handle($brand->id, rowGrantTypeData(settlement: $settlement, approval: $approval));

    expect($type->fresh()->isRowTicket())->toBeTrue();
})->with([
    'free' => [RegistrationSettlement::Free, RegistrationApproval::None],
    'instant' => [RegistrationSettlement::Instant, RegistrationApproval::None],
    'invoice' => [RegistrationSettlement::Invoice, RegistrationApproval::None],
    'free with approval' => [RegistrationSettlement::Free, RegistrationApproval::Required],
    'instant with approval' => [RegistrationSettlement::Instant, RegistrationApproval::Required],
    'invoice with approval' => [RegistrationSettlement::Invoice, RegistrationApproval::Required],
]);

it('keeps a row ticket on any list of payment methods, the settlement derived from the list', function (array $methods, ?string $default, RegistrationSettlement $stored): void {
    $brand = $this->withBrand();

    $type = app(CreateRegistrationType::class)->handle($brand->id, rowGrantTypeData(
        settlement: RegistrationSettlement::Instant,
        paymentMethods: $methods,
        defaultPaymentMethod: $default,
    ))->fresh();

    expect($type->isRowTicket())->toBeTrue()
        ->and($type->settlement)->toBe($stored)
        ->and($type->allowedPaymentMethods())->toBe($methods)
        ->and($type->default_payment_method)->toBe($default);
})->with([
    'every account the brand offers' => [[], null, RegistrationSettlement::Instant],
    'a list with invoice among others' => [['stripe', 'bank_transfer', 'invoice'], 'bank_transfer', RegistrationSettlement::Instant],
    'invoice only' => [['invoice'], 'invoice', RegistrationSettlement::Invoice],
]);

it('refuses each broken rule at the field the organiser fixes', function (Closure $data, string $field): void {
    $brand = $this->withBrand();

    $errors = rowGrantErrors(fn () => app(CreateRegistrationType::class)->handle($brand->id, $data()));

    expect($errors)->toHaveKey($field)
        ->and(RegistrationType::query()->count())->toBe(0);
})->with([
    'a row of one seat' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1),
        rowGrantSeating(min: 1, max: 4),
    ]), 'grants.1.rowSeatsMin'],
    'the largest below the smallest' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6),
        rowGrantSeating(min: 8, max: 6),
    ]), 'grants.1.rowSeatsMax'],
    'fewer seats than people' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6),
        rowGrantSeating(min: 5, max: 10),
    ]), 'grants.1.rowSeatsMin'],
    'people counted over several admission grants' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'player', quantity: 5),
        new GrantData(kind: GrantKind::Admission, role: 'coach', quantity: 1),
        rowGrantSeating(min: 5, max: 10),
    ]), 'grants.2.rowSeatsMin'],
    'only the smallest size' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6),
        new GrantData(kind: GrantKind::Seating, role: 'row', quantity: 1, resourceTypeIds: [(string) Str::ulid()], seatingMode: SeatingMode::Pick, rowSeatsMin: 6),
    ]), 'grants.1.rowSeatsMax'],
    'the operator assigning seats' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6),
        rowGrantSeating(mode: SeatingMode::Assign),
    ]), 'grants.1.seatingMode'],
    'two rows in one grant' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6),
        rowGrantSeating(quantity: 2),
    ]), 'grants.1.quantity'],
    'several per registration' => [fn (): RegistrationTypeData => rowGrantTypeData(maxQuantityPerRegistration: 2), 'maxQuantityPerRegistration'],
    'external settlement' => [fn (): RegistrationTypeData => rowGrantTypeData(settlement: RegistrationSettlement::External), 'settlement'],
    'nobody to seat' => [fn (): RegistrationTypeData => rowGrantTypeData([rowGrantSeating(min: 2, max: 4)]), 'grants'],
    'a row on an admission grant' => [fn (): RegistrationTypeData => rowGrantTypeData([
        new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6, rowSeatsMin: 6, rowSeatsMax: 10),
    ]), 'grants.0.rowSeatsMin'],
]);

it('collects every broken row rule at once', function (): void {
    $brand = $this->withBrand();

    $errors = rowGrantErrors(fn () => app(CreateRegistrationType::class)->handle($brand->id, rowGrantTypeData(
        [
            new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 6),
            rowGrantSeating(min: 4, max: 10, mode: SeatingMode::Assign, quantity: 3),
        ],
        settlement: RegistrationSettlement::External,
        maxQuantityPerRegistration: 4,
    )));

    expect(array_keys($errors))->toEqualCanonicalizing([
        'grants.1.rowSeatsMin',
        'grants.1.seatingMode',
        'grants.1.quantity',
        'maxQuantityPerRegistration',
        'settlement',
    ]);
});

it('guards an update the same way', function (): void {
    $brand = $this->withBrand();

    $type = app(CreateRegistrationType::class)->handle($brand->id, rowGrantTypeData());

    $errors = rowGrantErrors(fn () => app(UpdateRegistrationType::class)->handle($type, rowGrantTypeData(maxQuantityPerRegistration: 3)));

    expect($errors)->toHaveKey('maxQuantityPerRegistration')
        ->and($type->fresh()->max_quantity_per_registration)->toBeNull();
});

it('freezes the row grant once the type has sold', function (): void {
    $brand = $this->withBrand();

    $data = rowGrantTypeData();
    $type = app(CreateRegistrationType::class)->handle($brand->id, $data);
    Registration::factory()->forType($type)->create();

    $wider = new RegistrationTypeData(
        eventId: $type->event_id,
        name: $data->name,
        visibility: $data->visibility,
        approval: $data->approval,
        settlement: $data->settlement,
        confirmationGate: $data->confirmationGate,
        termsDays: $data->termsDays,
        grants: [
            $data->grants[0],
            new GrantData(
                kind: GrantKind::Seating,
                role: 'row',
                quantity: 1,
                resourceTypeIds: $type->rowGrant()?->resourceTypeIds,
                seatingMode: SeatingMode::Pick,
                rowSeatsMin: 6,
                rowSeatsMax: 12,
            ),
        ],
    );

    $errors = rowGrantErrors(fn () => app(UpdateRegistrationType::class)->handle($type, $wider));

    expect($errors)->toHaveKey('grants')
        ->and($type->fresh()->rowGrant()?->rowSeatsMax)->toBe(10);
});

it('shows a refusal of the type editor at the row field', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Clan row',
            'visibility' => 'public',
            'approval' => 'none',
            'settlement' => 'free',
            'confirmationGate' => 'on_submit',
            'termsDays' => 0,
            'grants' => [
                ['kind' => 'admission', 'role' => 'visitor', 'quantity' => 6],
                [
                    'kind' => 'seating',
                    'role' => 'row',
                    'quantity' => 1,
                    'resourceTypeIds' => [(string) Str::ulid()],
                    'seatingMode' => 'pick',
                    'rowSeatsMin' => 4,
                    'rowSeatsMax' => 10,
                ],
            ],
        ])
        ->assertSessionHasErrors('grants.1.rowSeatsMin');

    expect(RegistrationType::withoutBrandScope()->where('name', 'Clan row')->exists())->toBeFalse();
});

it('stores a row type saved from the type editor', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Clan row',
            'visibility' => 'public',
            'approval' => 'required',
            'settlement' => 'free',
            'confirmationGate' => 'on_approval',
            'termsDays' => 0,
            'grants' => [
                ['kind' => 'admission', 'role' => 'visitor', 'quantity' => 6],
                [
                    'kind' => 'seating',
                    'role' => 'row',
                    'quantity' => 1,
                    'resourceTypeIds' => [(string) Str::ulid()],
                    'seatingMode' => 'pick',
                    'rowSeatsMin' => 6,
                    'rowSeatsMax' => 10,
                ],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $type = RegistrationType::withoutBrandScope()->where('name', 'Clan row')->sole();

    expect($type->rowGrant()?->rowSeatsMin)->toBe(6)
        ->and($type->rowGrant()?->rowSeatsMax)->toBe(10);
});

it('carries the row size in RegistrationConfirmed and leaves every other grant as it was', function (): void {
    $this->withBrand();
    $categoryId = (string) Str::ulid();

    $type = RegistrationType::factory()->rowTicket(categoryIds: [$categoryId])->create();
    $registration = Registration::factory()->forType($type)->create();

    Event::fake([RegistrationConfirmed::class]);

    app(ConfirmRegistration::class)->handle($registration);

    Event::assertDispatched(RegistrationConfirmed::class, function (RegistrationConfirmed $event) use ($categoryId): bool {
        expect($event->grants)->toBe([
            [
                'kind' => 'admission',
                'role' => 'visitor',
                'quantity' => 6,
                'resource_type_id' => null,
                'resource_type_ids' => null,
                'seating_mode' => null,
                'row_seats_min' => null,
                'row_seats_max' => null,
            ],
            [
                'kind' => 'seating',
                'role' => 'row',
                'quantity' => 1,
                'resource_type_id' => null,
                'resource_type_ids' => [$categoryId],
                'seating_mode' => 'pick',
                'row_seats_min' => 6,
                'row_seats_max' => 10,
            ],
        ]);

        return true;
    });
});

it('reads a grant stored before the row fields existed as no row grant', function (): void {
    $this->withBrand();

    $type = RegistrationType::factory()->create();

    // The JSON a type saved before #611 holds: no row keys at all.
    $type->getConnection()->table('registration_types')->where('id', $type->id)->update([
        'grants' => json_encode([[
            'kind' => 'seating',
            'role' => 'seat',
            'quantity' => 2,
            'resourceTypeId' => null,
            'resourceTypeIds' => [(string) Str::ulid()],
            'seatingMode' => 'pick',
        ]]),
    ]);

    $grant = $type->fresh()->grants->toCollection()->sole();

    expect($grant->rowSeatsMin)->toBeNull()
        ->and($grant->rowSeatsMax)->toBeNull()
        ->and($grant->isRowGrant())->toBeFalse()
        ->and($grant->toEventPayload())->toMatchArray(['quantity' => 2, 'row_seats_min' => null, 'row_seats_max' => null])
        ->and($type->fresh()->isRowTicket())->toBeFalse();
});

<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\PlaceRegistrationLineInCart;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Events\RegistrationSettlementRequested;

/**
 * ADR-0081 (D-SRO-05): a registration never has two payables. Commerce
 * refuses to place a second registration line while a live one exists or a
 * pending order line already settles the registration.
 *
 * Helper names prefixed `singlePayable`: Pest helpers are process-global.
 */
function singlePayableFire(Brand $brand, string $registrantUserId, string $registrationId, string $requestKey, bool $payAgain = true): void
{
    event(new RegistrationSettlementRequested(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        registrantUserId: $registrantUserId,
        settlement: 'instant',
        billingParty: [
            'organization_name' => null,
            'recipient_name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'address_line' => null,
            'postal_code' => null,
            'city' => null,
            'country_code' => 'DE',
            'vat_id' => null,
        ],
        lines: [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
        priceDisplay: 'gross',
        termsDays: 14,
        requestedAt: now()->toIso8601String(),
        requestKey: $requestKey,
        payAgain: $payAgain,
    ));
}

function singlePayableBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

function singlePayableLines(string $registrationId): int
{
    return CartLine::withoutBrandScope()
        ->where('kind', CartLineKind::Registration)
        ->where('ref_id', $registrationId)
        ->count();
}

function singlePayablePlace(Brand $brand, string $userId, string $registrationId, string $requestKey, bool $payAgain = true): ?CartLine
{
    return app(PlaceRegistrationLineInCart::class)->handle(
        $brand->getKey(),
        $userId,
        $registrationId,
        $requestKey,
        [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
        payAgain: $payAgain,
    );
}

it('refuses a second payable while one is live', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    singlePayableFire($brand, $userId, $registrationId, (string) Str::ulid());
    singlePayableFire($brand, $userId, $registrationId, (string) Str::ulid());

    expect(singlePayableLines($registrationId))->toBe(1);
});

it('returns the live line instead of placing another', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    $first = singlePayablePlace($brand, $userId, $registrationId, 'one');
    $second = singlePayablePlace($brand, $userId, $registrationId, 'two');

    expect($second?->getKey())->toBe($first?->getKey())
        ->and(singlePayableLines($registrationId))->toBe(1);
});

it('places nothing while a pending order line already settles the registration', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    $order = Order::factory()->forPayer($userId)->create();
    OrderLine::factory()->forOrder($order)->create([
        'settles_kind' => CartLineKind::Registration->value,
        'settles_ref' => $registrationId,
    ]);

    expect(singlePayablePlace($brand, $userId, $registrationId, 'again'))->toBeNull()
        ->and(singlePayableLines($registrationId))->toBe(0);
});

it('places a new line after the earlier one expired', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    $first = singlePayablePlace($brand, $userId, $registrationId, 'one');
    $cart = Cart::withoutBrandScope()->findOrFail($first->cart_id);
    $cart->forceFill(['status' => CartStatus::Expired])->save();

    $second = singlePayablePlace($brand, $userId, $registrationId, 'two');

    expect($second)->not->toBeNull()
        ->and($second->getKey())->not->toBe($first->getKey());
});

it('places nothing while a pending legacy direct order settles the registration', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    Order::factory()->forPayer($userId)->settles('registration', $registrationId)->create();

    expect(singlePayablePlace($brand, $userId, $registrationId, 'again'))->toBeNull()
        ->and(singlePayableLines($registrationId))->toBe(0);
});

it('counts a removed line in an open cart as the payable and returns it', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    $first = singlePayablePlace($brand, $userId, $registrationId, 'one');
    $first->forceFill(['removed_at' => now()])->save();

    $second = singlePayablePlace($brand, $userId, $registrationId, 'two');

    expect($second?->getKey())->toBe($first->getKey())
        ->and(singlePayableLines($registrationId))->toBe(1);
});

it('places a priced amendment delta next to the live original line', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    singlePayableFire($brand, $userId, $registrationId, $registrationId, payAgain: false);
    singlePayableFire($brand, $userId, $registrationId, (string) Str::ulid(), payAgain: false);

    expect(singlePayableLines($registrationId))->toBe(2);
});

it('places a priced amendment delta while the original order is pending', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    $order = Order::factory()->forPayer($userId)->create();
    OrderLine::factory()->forOrder($order)->create([
        'settles_kind' => CartLineKind::Registration->value,
        'settles_ref' => $registrationId,
    ]);
    Order::factory()->forPayer($userId)->settles('registration', $registrationId)->create();

    singlePayableFire($brand, $userId, $registrationId, (string) Str::ulid(), payAgain: false);

    expect(singlePayableLines($registrationId))->toBe(1);
});

it('prefers the live line over a removed one when the guard answers', function (): void {
    $brand = singlePayableBrand();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    $removed = singlePayablePlace($brand, $userId, $registrationId, 'one', payAgain: false);
    $live = singlePayablePlace($brand, $userId, $registrationId, 'two', payAgain: false);
    $removed->forceFill(['removed_at' => now()])->save();

    expect(singlePayablePlace($brand, $userId, $registrationId, 'three')?->getKey())->toBe($live->getKey());
});

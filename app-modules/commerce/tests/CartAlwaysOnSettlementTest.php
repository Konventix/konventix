<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\PlaceOrderFromSettlementRequest;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\InvoiceIssued;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Events\RegistrationSettlementRequested;

/**
 * ADR-0080 point 2: an `instant` settlement request becomes a cart line on
 * every brand — no brand ever switched anything on here. Old direct orders
 * placed before the change keep their pay page and their sweep (spec §3.4).
 *
 * Helper names prefixed `alwaysOn*` — Pest helpers are process-global.
 */
function alwaysOnBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::query()->first() ?? Operator::factory()->create())->save();

    return $brand;
}

/**
 * @return array<string, mixed>
 */
function alwaysOnPayload(Brand $brand, string $registrantUserId, string $settlement = 'instant'): array
{
    return [
        'registrationId' => (string) Str::ulid(),
        'registrationTypeId' => (string) Str::ulid(),
        'eventId' => (string) Str::ulid(),
        'brandId' => $brand->getKey(),
        'registrantUserId' => $registrantUserId,
        'settlement' => $settlement,
        'billingParty' => [
            'organization_name' => null,
            'recipient_name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'address_line' => null,
            'postal_code' => null,
            'city' => null,
            'country_code' => 'DE',
            'vat_id' => null,
        ],
        'lines' => [
            ['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard'],
        ],
        'priceDisplay' => 'gross',
        'termsDays' => 14,
        'requestedAt' => now()->toIso8601String(),
        'requestKey' => (string) Str::ulid(),
    ];
}

it('turns an instant settlement request into a cart line on a brand that never had a shop switch', function (): void {
    $brand = alwaysOnBrand();
    $registrantUserId = (string) Str::ulid();
    $payload = alwaysOnPayload($brand, $registrantUserId);

    event(new RegistrationSettlementRequested(...$payload));

    $line = CartLine::query()->where('kind', CartLineKind::Registration)->sole();

    expect($line->ref_id)->toBe($payload['registrationId'])
        ->and(Cart::withoutBrandScope()->whereKey($line->cart_id)->value('payer_user_id'))->toBe($registrantUserId)
        ->and(Order::query()->count())->toBe(0);
});

it('keeps an invoice settlement request a direct order', function (): void {
    $brand = alwaysOnBrand();
    Event::fake([OrderPlaced::class, InvoiceIssued::class]);
    $payload = alwaysOnPayload($brand, (string) Str::ulid(), 'invoice');

    event(new RegistrationSettlementRequested(...$payload));

    expect(Order::query()->where('settles_id', $payload['registrationId'])->exists())->toBeTrue()
        ->and(CartLine::query()->count())->toBe(0);
});

it('cancels the registration of a cart line that expires on a brand that never had a shop switch', function (): void {
    $brand = alwaysOnBrand();
    $payload = alwaysOnPayload($brand, (string) Str::ulid());
    event(new RegistrationSettlementRequested(...$payload));
    Event::fake([CartLineExpired::class]);

    $this->travel(Cart::LIFETIME_MINUTES + 1)->minutes();
    app(ExpireCarts::class)->handle();

    Event::assertDispatched(CartLineExpired::class, fn (CartLineExpired $event): bool => $event->refId === $payload['registrationId']);
});

it('keeps an old direct instant order payable on its pay page', function (): void {
    $brand = alwaysOnBrand();
    $payer = User::factory()->create();
    Event::fake([OrderPlaced::class]);
    $payload = alwaysOnPayload($brand, $payer->getKey());

    // What the listener placed before ADR-0080: the direct order of an
    // instant request, placed through the Action that still places invoice
    // orders today.
    $order = app(PlaceOrderFromSettlementRequest::class)->handle(
        registrationId: $payload['registrationId'],
        brandId: $payload['brandId'],
        settlement: 'instant',
        billingParty: $payload['billingParty'],
        lines: $payload['lines'],
        priceDisplay: $payload['priceDisplay'],
        termsDays: $payload['termsDays'],
        requestKey: $payload['requestKey'],
        payerUserId: $payer->getKey(),
    );

    $this->actingAs($payer)
        ->get('/pay/registration/'.$payload['registrationId'])
        ->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

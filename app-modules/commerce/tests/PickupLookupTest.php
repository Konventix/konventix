<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PickupOrderData;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Fulfillment\PickupCode;
use Konventix\Commerce\Fulfillment\PickupOrderViews;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\PickupOrdersQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;

/**
 * F5c (D-COM-22, D-COM-23, ADR-0087 point 6): the lookup the pickup point's
 * console (F5d) and the entrance app's `PickupHandover` contract read — an
 * order by its code, its reference or its buyer, with its lines and what is
 * left of each, the buyer's name and whether their ticket is checked in. The
 * hints never gate. Local helpers are prefixed `pickupLookup*`.
 */

/**
 * The orders `PickupOrdersQuery` finds, as the console asks it.
 *
 * @param  list<string>  $brandIds
 * @return list<Order>
 */
function pickupLookupFind(array $brandIds, ?string $eventId = null, string $term = '', bool $openOnly = false): array
{
    return app(ActionDispatcher::class)
        ->query(PickupOrdersQuery::class, $brandIds, $eventId, $term, $openOnly)
        ->orderBy('orders.id')
        ->get()
        ->all();
}

/** @return list<string> */
function pickupLookupIds(array $orders): array
{
    return array_map(fn (Order $order): string => (string) $order->getKey(), $orders);
}

it('finds an order by its code, however it is typed or scanned', function (): void {
    $brand = fulfillmentBrand();
    pickupCodeActAs($brand);
    [$order] = pickupCodePaidOrder($brand, User::factory()->create());
    [$other] = pickupCodePaidOrder($brand, User::factory()->create());
    $code = $order->pickup_code;

    foreach ([
        $code,
        strtolower($code),
        str_replace('-', '', $code),
        '  '.strtolower($code).' ',
        PickupCode::qrPayload($code),
        // Pasted from a mail or a chat: an en dash for the hyphen, a
        // non-breaking space around it.
        "\u{00A0}".str_replace('-', "\u{2013}", strtolower($code))."\u{00A0}",
        substr($code, 0, 4),
        substr($code, 0, 6),
    ] as $typed) {
        $found = pickupLookupIds(pickupLookupFind([$brand->getKey()], null, $typed));

        expect($found)->toContain($order->getKey());
    }

    // A whole code finds that order and no other.
    expect(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, $code)))->toBe([(string) $order->getKey()])
        ->and(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, $other->pickup_code)))->toBe([(string) $other->getKey()])
        // A code nobody holds finds nothing.
        ->and(pickupLookupFind([$brand->getKey()], null, 'ZZZZ-ZZZZ'))->toBe([]);
});

it('finds an order by its reference and by who bought it', function (): void {
    $brand = fulfillmentBrand();
    pickupCodeActAs($brand);
    $erika = User::factory()->create(['name' => 'Erika Musterfrau', 'email' => 'erika@musterfrau.example']);
    $max = User::factory()->create(['name' => 'Max Mustermann', 'email' => 'max@mustermann.example']);
    [$forErika] = pickupCodePaidOrder($brand, $erika);
    [$forMax] = pickupCodePaidOrder($brand, $max);
    $forMax->forceFill(['billing_party' => BillingPartyData::ofAccount('Max M.', 'billing@max.example')])->save();

    $reference = strtoupper(substr((string) $forErika->getKey(), -8));

    expect(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, $reference)))->toBe([(string) $forErika->getKey()])
        // The billing party's name and e-mail, and the account's.
        ->and(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, 'Max M.')))->toBe([(string) $forMax->getKey()])
        ->and(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, 'billing@max')))->toBe([(string) $forMax->getKey()])
        ->and(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, 'musterfrau')))->toBe([(string) $forErika->getKey()])
        ->and(pickupLookupFind([$brand->getKey()], null, 'nobody at all'))->toBe([]);
});

it('keeps to the event it is asked about', function (): void {
    $brand = fulfillmentBrand();
    pickupCodeActAs($brand);
    [$here] = pickupCodePaidOrder($brand, User::factory()->create());
    [$there] = pickupCodePaidOrder($brand, User::factory()->create());

    expect(pickupLookupIds(pickupLookupFind([$brand->getKey()], $here->event_id, $here->pickup_code)))->toBe([(string) $here->getKey()])
        // A code of another event is not found at this event's point.
        ->and(pickupLookupFind([$brand->getKey()], $here->event_id, $there->pickup_code))->toBe([])
        ->and(pickupLookupIds(pickupLookupFind([$brand->getKey()], $here->event_id)))->toBe([(string) $here->getKey()])
        ->and(pickupLookupFind([$brand->getKey()], (string) Str::ulid()))->toBe([]);
});

it('keeps to the brands it is asked about, and the same code in two brands is two orders', function (): void {
    $brand = fulfillmentBrand();
    pickupCodeActAs($brand);
    [$mine] = pickupCodePaidOrder($brand, User::factory()->create());

    $other = Brand::factory()->create();
    $foreign = Order::factory()->make(['status' => OrderStatus::Paid, 'fulfillment_type' => FulfillmentType::PickupAtEvent]);
    $foreign->brand_id = $other->getKey();
    $foreign->pickup_code = $mine->pickup_code;
    $foreign->paid_at = now();
    $foreign->save();

    expect(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, $mine->pickup_code)))->toBe([(string) $mine->getKey()])
        ->and(pickupLookupIds(pickupLookupFind([$other->getKey()], null, $mine->pickup_code)))->toBe([(string) $foreign->getKey()])
        ->and(pickupLookupFind([], null, $mine->pickup_code))->toBe([])
        ->and(pickupLookupFind([(string) Str::ulid()], null, $mine->pickup_code))->toBe([]);
});

it('finds paid pickup orders only', function (): void {
    $brand = fulfillmentBrand();
    pickupCodeActAs($brand);
    $buyer = User::factory()->create();
    [$paid] = pickupCodePaidOrder($brand, $buyer);
    [$refunded] = pickupCodePaidOrder($brand, User::factory()->create());
    $refunded->forceFill(['status' => OrderStatus::Refunded])->save();
    $unpaid = pickupCodeOrder($brand, User::factory()->create());
    [$none] = pickupCodePaidOrder($brand, User::factory()->create(), type: FulfillmentType::None);
    [$atOrganiser] = pickupCodePaidOrder($brand, User::factory()->create(), type: FulfillmentType::Pickup);

    $found = pickupLookupIds(pickupLookupFind([$brand->getKey()]));

    expect($found)->toContain((string) $paid->getKey())
        ->and($found)->toContain((string) $atOrganiser->getKey())
        ->and($found)->not->toContain((string) $refunded->getKey())
        ->and($found)->not->toContain((string) $unpaid->getKey())
        ->and($found)->not->toContain((string) $none->getKey());
});

it('can narrow to orders with something left to hand over', function (): void {
    $brand = fulfillmentBrand();
    pickupCodeActAs($brand);
    [$open] = pickupCodePaidOrder($brand, User::factory()->create());
    [$done, $doneLine] = pickupCodePaidOrder($brand, User::factory()->create());
    app(HandOverLines::class)->handle($done, [$doneLine->getKey() => 6]);

    expect(pickupLookupIds(pickupLookupFind([$brand->getKey()], null, '', openOnly: true)))->toBe([(string) $open->getKey()])
        ->and(pickupLookupIds(pickupLookupFind([$brand->getKey()])))->toHaveCount(2);
});

it('refuses a reader who may not hand goods over', function (): void {
    $brand = fulfillmentBrand();
    pickupCodePaidOrder($brand, User::factory()->create());
    pickupCodeActAs($brand, ['platform.access-admin', 'commerce.view-orders']);

    expect(fn () => pickupLookupFind([$brand->getKey()]))->toThrow(AuthorizationDenied::class);
});

it('lets the system read it for the contract of the entrance app', function (): void {
    $brand = fulfillmentBrand();
    [$order] = pickupCodePaidOrder($brand, User::factory()->create());

    $found = app(ActionDispatcher::class)->as(Actor::system('admission:pickup-handover'))
        ->query(PickupOrdersQuery::class, [$brand->getKey()], $order->event_id, PickupCode::qrPayload($order->pickup_code))
        ->get();

    expect($found->modelKeys())->toBe([(string) $order->getKey()]);
});

it('describes an order with its lines, what is left of each and the highest age mark', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create(['name' => 'Erika Musterfrau']);
    [$order, $line] = pickupCodePaidOrder($brand, $buyer, quantity: 6, productAttributes: ['age_restriction' => AgeRestriction::From18]);
    CreditNoteLine::factory()->create(['order_line_id' => $line->getKey(), 'quantity' => 1]);
    app(HandOverLines::class)->handle($order, [$line->getKey() => 2], ageConfirmed: true);

    [$view] = app(PickupOrderViews::class)->forOrders([$order->fresh()]);

    expect($view)->toBeInstanceOf(PickupOrderData::class)
        ->and($view->orderId)->toBe((string) $order->getKey())
        ->and($view->orderReference)->toBe(strtoupper(substr((string) $order->getKey(), -8)))
        ->and($view->pickupCode)->toBe($order->pickup_code)
        ->and($view->fulfillmentType)->toBe(FulfillmentType::PickupAtEvent)
        ->and($view->eventId)->toBe($order->event_id)
        ->and($view->buyerName)->toBe('Erika Musterfrau')
        ->and($view->open)->toBeTrue()
        ->and($view->minimumAge)->toBe(18)
        ->and($view->lines)->toHaveCount(1)
        ->and($view->lines[0]->orderLineId)->toBe((string) $line->getKey())
        ->and($view->lines[0]->label)->toBe('Club Mate')
        ->and($view->lines[0]->quantity)->toBe(6)
        ->and($view->lines[0]->handedOverQuantity)->toBe(2)
        ->and($view->lines[0]->creditedQuantity)->toBe(1)
        ->and($view->lines[0]->leftQuantity)->toBe(3)
        ->and($view->lines[0]->status)->toBe(FulfillmentStatus::Prepared)
        ->and($view->lines[0]->minimumAge)->toBe(18)
        ->and($view->lines[0]->handedOverAt)->not->toBeNull();

    app(HandOverLines::class)->handle($order->fresh(), [$line->getKey() => 3], ageConfirmed: true);
    [$done] = app(PickupOrderViews::class)->forOrders([$order->fresh()]);

    expect($done->open)->toBeFalse()
        ->and($done->minimumAge)->toBeNull()
        ->and($done->lines[0]->status)->toBe(FulfillmentStatus::HandedOver);
});

it('hints whether the bound ticket is checked in, and never blocks on it', function (): void {
    $brand = fulfillmentBrand();
    [$order] = pickupCodePaidOrder($brand, User::factory()->create());

    [$before] = app(PickupOrderViews::class)->forOrders([$order]);
    expect($before->ticketCheckedIn)->toBeFalse();

    event(new AdmissionCheckedIn(
        checkInId: (string) Str::ulid(),
        admissionId: (string) $order->admission_id,
        registrationId: (string) Str::ulid(),
        eventId: (string) $order->event_id,
        brandId: $brand->getKey(),
        eventDayId: null,
        checkpointId: null,
        direction: 'in',
        scannedAt: now()->toIso8601String(),
    ));

    [$after] = app(PickupOrderViews::class)->forOrders([$order]);
    expect($after->ticketCheckedIn)->toBeTrue()
        // The order is still collectable either way (D-COM-23): the hint is not a gate.
        ->and($before->open)->toBeTrue()
        ->and($after->open)->toBeTrue();
});

it('has no ticket hint for pickup at the organiser, and names the buyer from the billing party when the account is out of reach', function (): void {
    $brand = fulfillmentBrand();
    [$order] = pickupCodePaidOrder($brand, User::factory()->create(['name' => 'Erika Musterfrau']), type: FulfillmentType::Pickup);
    $order->forceFill(['payer_user_id' => null, 'billing_party' => BillingPartyData::ofAccount('Billing Name', 'b@example.test')])->save();

    [$view] = app(PickupOrderViews::class)->forOrders([$order->fresh()]);

    expect($view->ticketCheckedIn)->toBeNull()
        ->and($view->eventId)->toBeNull()
        ->and($view->buyerName)->toBe('Billing Name');
});

it('describes many orders in the order given and leaves out an order without a code', function (): void {
    $brand = fulfillmentBrand();
    [$first] = pickupCodePaidOrder($brand, User::factory()->create());
    [$second] = pickupCodePaidOrder($brand, User::factory()->create());
    $unpaid = pickupCodeOrder($brand, User::factory()->create());

    $views = app(PickupOrderViews::class)->forOrders([$second, $unpaid, $first]);

    expect(array_map(fn (PickupOrderData $view): string => $view->orderId, $views))->toBe([(string) $second->getKey(), (string) $first->getKey()])
        ->and(app(PickupOrderViews::class)->forOrders([]))->toBe([]);
});

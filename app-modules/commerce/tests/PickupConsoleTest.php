<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Actions\MarkLinePrepared;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Data\PickupLineData;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PickupProgress;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * F5d (D-COM-23, D-COM-24, D-COM-31, D-COM-33): the pickup point's console of
 * one event — open pickups with a status filter and a search, "prepared" and
 * the handover with partial quantities and the age confirmation (all through
 * F5b's Actions, audited as the signed-in person), and the picking list with
 * its CSV. Local helpers are prefixed `pickupConsole*`.
 */

/** The console's address for the brand's operator (`pickupCodeActAs()` set the host). */
function pickupConsoleUrl(Brand $brand, string $eventId, string $path = '', array $query = []): string
{
    $url = 'http://admin.'.$brand->operator_id.'.test/admin/events/'.$eventId.'/pickups'.$path;

    return $query === [] ? $url : $url.'?'.http_build_query($query);
}

/**
 * A paid pickup order of `$quantity` units of `$variant`, bought by `$payer`
 * (who gets a ticket to the variant's event first), through the real cart.
 *
 * @return array{0: Order, 1: OrderLine}
 */
function pickupConsolePaidOrder(Brand $brand, User $payer, ProductVariant $variant, int $quantity): array
{
    fulfillmentTicket((string) $variant->product->event_id, (string) $payer->getKey());

    $cart = app(OpenCart::class)->handle($brand->getKey(), $payer->getKey());
    app(AddProductToCart::class)->handle($cart, ProductVariant::query()->findOrFail($variant->getKey()), $quantity);
    $account = SettlementAccount::query()->where('provider', SettlementAccount::PROVIDER_STRIPE)->first() ?? cartCheckoutAccount();
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($payer));

    $order = commerceBookPayment(Order::query()->where('payer_user_id', $payer->getKey())->latest('created_at')->latest('id')->firstOrFail())->fresh();

    return [$order, OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', 'product')->sole()];
}

/** The message the last console request flashed for the handover form. */
function pickupConsoleError(): string
{
    return (string) (session('errors')?->first('handover') ?? '');
}

/**
 * The event with its pickup point, a console user and one order at each step —
 * paid, prepared, partly handed over, done — of the same product.
 *
 * @return array{brand: Brand, admin: User, eventId: string, variant: ProductVariant, orders: array<string, array{0: Order, 1: OrderLine}>}
 */
function pickupConsoleCounter(): array
{
    $brand = fulfillmentBrand();
    $admin = pickupCodeActAs($brand);
    $eventId = (string) Str::ulid();
    fulfillmentPickupPoint($eventId);
    $variant = fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId, ['deposit_gross' => '0.60']);

    $orders = [
        'paid' => pickupConsolePaidOrder($brand, User::factory()->create(['name' => 'Paula Paid', 'email' => 'paula@example.test']), $variant, 6),
        'prepared' => pickupConsolePaidOrder($brand, User::factory()->create(['name' => 'Peter Prepared', 'email' => 'peter@example.test']), $variant, 4),
        'partial' => pickupConsolePaidOrder($brand, User::factory()->create(['name' => 'Petra Partial', 'email' => 'petra@example.test']), $variant, 5),
        'done' => pickupConsolePaidOrder($brand, User::factory()->create(['name' => 'Dora Done', 'email' => 'dora@example.test']), $variant, 3),
    ];

    app(MarkLinePrepared::class)->handle($orders['prepared'][1]);
    app(HandOverLines::class)->handle($orders['partial'][0], [(string) $orders['partial'][1]->getKey() => 2]);
    app(HandOverLines::class)->handle($orders['done'][0], [(string) $orders['done'][1]->getKey() => 3]);

    return ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'variant' => $variant, 'orders' => $orders];
}

it('reads an order as one of four steps, by what is left and what is packed', function (): void {
    $line = fn (int $left, int $handed, FulfillmentStatus $status, int $credited = 0): PickupLineData => new PickupLineData(
        orderLineId: (string) Str::ulid(),
        label: 'Club Mate',
        quantity: $left + $handed + $credited,
        handedOverQuantity: $handed,
        creditedQuantity: $credited,
        leftQuantity: $left,
        status: $status,
        minimumAge: null,
        preparedAt: null,
        handedOverAt: null,
    );

    expect(PickupProgress::of([$line(6, 0, FulfillmentStatus::Paid)]))->toBe(PickupProgress::Paid)
        ->and(PickupProgress::of([$line(6, 0, FulfillmentStatus::Prepared)]))->toBe(PickupProgress::Prepared)
        // One packed, one not: the packers still have work.
        ->and(PickupProgress::of([$line(6, 0, FulfillmentStatus::Prepared), $line(2, 0, FulfillmentStatus::Paid)]))->toBe(PickupProgress::Paid)
        ->and(PickupProgress::of([$line(4, 2, FulfillmentStatus::Prepared)]))->toBe(PickupProgress::PartiallyHandedOver)
        // A partial handover shows as partial whatever is unpacked beside it.
        ->and(PickupProgress::of([$line(4, 2, FulfillmentStatus::Prepared), $line(2, 0, FulfillmentStatus::Paid)]))->toBe(PickupProgress::PartiallyHandedOver)
        ->and(PickupProgress::of([$line(0, 6, FulfillmentStatus::HandedOver)]))->toBe(PickupProgress::Done)
        // Everything refunded away is done too: nothing is left to give out.
        ->and(PickupProgress::of([$line(0, 0, FulfillmentStatus::Paid, credited: 6)]))->toBe(PickupProgress::Done)
        ->and(PickupProgress::of([]))->toBe(PickupProgress::Done);
});

it('lists the open pickups of the event with the numbers of every step', function (): void {
    $counter = pickupConsoleCounter();
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = $counter;

    // Another event of the brand, an unpaid order and a refunded one are not on this list.
    [$elsewhere] = pickupCodePaidOrder($brand, User::factory()->create());
    $unpaid = pickupCodeOrder($brand, User::factory()->create(), eventId: $eventId);
    [$refunded] = pickupCodePaidOrder($brand, User::factory()->create(), eventId: $eventId);
    $refunded->forceFill(['status' => OrderStatus::Refunded])->save();

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/pickups/Index')
            ->where('eventId', $eventId)
            ->where('status', 'open')
            ->where('pickupPoint.state', 'one')
            ->where('pickupPoint.names', ['Infopoint'])
            ->where('counts.all', 4)
            ->where('counts.open', 3)
            ->where('counts.paid', 1)
            ->where('counts.prepared', 1)
            ->where('counts.partial', 1)
            ->where('counts.done', 1)
            ->where('truncated', false)
            ->where('selected', null)
            ->where('orders', fn ($rows): bool => collect($rows)->pluck('orderId')->sort()->values()->all() === collect([
                $orders['paid'][0]->getKey(), $orders['prepared'][0]->getKey(), $orders['partial'][0]->getKey(),
            ])->sort()->values()->all()));

    expect([$elsewhere->getKey(), $unpaid->getKey(), $refunded->getKey()])->each->toBeString();
});

it('filters by step and keeps the numbers of the whole list', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();

    foreach (['paid', 'prepared', 'partial', 'done'] as $step) {
        $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['status' => $step]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('status', $step)
                ->where('counts.all', 4)
                ->where('orders', fn ($rows): bool => collect($rows)->pluck('orderId')->all() === [(string) $orders[$step][0]->getKey()]));
    }

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['status' => 'all']))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('orders', 4));

    // A status nobody knows reads as the open list.
    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['status' => 'nonsense']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('status', 'open')->has('orders', 3));
});

it('searches by pickup code, buyer name, e-mail, order reference and ticket reference', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();
    [$paula] = $orders['paid'];
    $search = fn (string $term) => $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['status' => 'all', 'search' => $term]));
    $ids = function (string $term) use ($search): array {
        $found = [];
        $search($term)->assertInertia(function (AssertableInertia $page) use (&$found): void {
            $found = array_column($page->toArray()['props']['orders'], 'orderId');
        });

        return $found;
    };

    // The code as typed at a keyboard or read by a scanner.
    foreach ([$paula->pickup_code, strtolower($paula->pickup_code), str_replace('-', '', $paula->pickup_code), 'KVXP1.'.$paula->pickup_code] as $typed) {
        expect($ids($typed))->toBe([(string) $paula->getKey()]);
    }

    $ticketReference = strtoupper(substr((string) $paula->admission_id, -8));

    expect($ids('paula'))->toBe([(string) $paula->getKey()])
        ->and($ids('peter@example'))->toBe([(string) $orders['prepared'][0]->getKey()])
        ->and($ids(strtoupper(substr((string) $paula->getKey(), -8))))->toBe([(string) $paula->getKey()])
        // The ticket the order was bound to, typed the way the ticket prints it.
        ->and($ids(substr($ticketReference, 0, 4).'-'.substr($ticketReference, 4)))->toBe([(string) $paula->getKey()])
        ->and($ids(strtolower($ticketReference)))->toBe([(string) $paula->getKey()])
        // Pasted from a mail with the dash a word processor made of the hyphen.
        ->and($ids(substr($ticketReference, 0, 4)."\u{2013}".substr($ticketReference, 4)))->toBe([(string) $paula->getKey()])
        ->and($ids('nobody at all'))->toBe([]);

    $search('nobody at all')->assertInertia(fn (AssertableInertia $page) => $page->where('counts.all', 0)->where('selected', null));
});

it('opens the only match of a search, and the order the request names wherever it stands', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();
    [$paula, $paulaLine] = $orders['paid'];
    [$dora] = $orders['done'];

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['search' => $paula->pickup_code]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selected.orderId', (string) $paula->getKey())
            ->where('selected.pickupCode', $paula->pickup_code)
            ->where('selected.progress', 'paid')
            ->where('selected.lines.0.orderLineId', (string) $paulaLine->getKey())
            ->where('selected.lines.0.leftQuantity', 6));

    // Done orders are off the open list but their panel opens when asked for.
    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['order' => (string) $dora->getKey()]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selected.orderId', (string) $dora->getKey())
            ->where('selected.progress', 'done')
            ->where('selected.open', false)
            ->has('orders', 3));
});

it('shows the ticket holder and the check-in as a hint and never as a gate (D-COM-23)', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();
    [$order, $line] = $orders['paid'];

    $show = fn () => $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['order' => (string) $order->getKey()]));

    $show()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selected.buyerName', 'Paula Paid')
        ->where('selected.ticketCheckedIn', false));

    // The ticket holder is not at the event, and the goods go out all the same.
    $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))
        ->post(pickupConsoleUrl($brand, $eventId, "/orders/{$order->getKey()}/hand-over"), [
            'lines' => [['orderLineId' => (string) $line->getKey(), 'quantity' => 1]],
        ])->assertSessionHasNoErrors();

    expect($line->fresh()->handed_over_quantity)->toBe(1);

    event(new AdmissionCheckedIn(
        checkInId: (string) Str::ulid(),
        admissionId: (string) $order->admission_id,
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->getKey(),
        eventDayId: null,
        checkpointId: null,
        direction: 'in',
        scannedAt: now()->toIso8601String(),
    ));

    $show()->assertInertia(fn (AssertableInertia $page) => $page->where('selected.ticketCheckedIn', true));
});

it('hands over part of a line through the console, the rest stays, and every handover is audited', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();
    [$order, $line] = $orders['paid'];
    $post = fn (int $quantity) => $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))
        ->post(pickupConsoleUrl($brand, $eventId, "/orders/{$order->getKey()}/hand-over"), [
            'lines' => [['orderLineId' => (string) $line->getKey(), 'quantity' => $quantity]],
        ]);

    $post(2)->assertSessionHasNoErrors()->assertRedirect(pickupConsoleUrl($brand, $eventId));

    $line->refresh();
    expect($line->handed_over_quantity)->toBe(2)
        // Handing over a line nobody packed packs it on the way, and it stays open.
        ->and($line->fulfillment_status)->toBe(FulfillmentStatus::Prepared);

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['order' => (string) $order->getKey()]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selected.progress', 'partial')
            ->where('selected.lines.0.handedOverQuantity', 2)
            ->where('selected.lines.0.leftQuantity', 4)
            ->where('counts.partial', 2)
            ->where('counts.paid', 0));

    // More than is left is refused with a message, and nothing moves.
    $post(5)->assertSessionHasErrors('handover');
    expect(pickupConsoleError())->toContain('Only 4 of');
    expect($line->fresh()->handed_over_quantity)->toBe(2);

    $post(4)->assertSessionHasNoErrors();

    $line->refresh();
    $audits = AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->where('subject_id', $order->getKey())->orderBy('created_at')->orderBy('id')->get();

    expect($line->fulfillment_status)->toBe(FulfillmentStatus::HandedOver)
        ->and($line->handed_over_quantity)->toBe(6)
        ->and($audits)->toHaveCount(2)
        ->and($audits->pluck('actor_user_id')->unique()->all())->toBe([$admin->getKey()])
        ->and($audits->map(fn (AuditLogEntry $entry): array => [$entry->context['quantity'], $entry->context['completed']])->all())
        ->toEqualCanonicalizing([[2, false], [4, true]]);

    $post(1)->assertSessionHasErrors(['handover']);
});

it('refuses a lineless handover and a line of another order, with a message and no change', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();
    [$order] = $orders['paid'];
    [, $strangersLine] = $orders['prepared'];
    $url = pickupConsoleUrl($brand, $eventId, "/orders/{$order->getKey()}/hand-over");

    $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))
        ->post($url, ['lines' => [['orderLineId' => (string) $strangersLine->getKey(), 'quantity' => 1]]])
        ->assertSessionHasErrors('handover');
    expect(pickupConsoleError())->toContain('does not belong to this order');

    $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))
        ->post($url, ['lines' => [['orderLineId' => (string) $strangersLine->getKey(), 'quantity' => 0]]])
        ->assertSessionHasErrors('handover');
    expect(pickupConsoleError())->toContain('Choose at least one line');

    // A malformed body is the form's error, not a 500.
    $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))
        ->post($url, ['lines' => [['orderLineId' => 'not-a-ulid', 'quantity' => 1]]])
        ->assertSessionHasErrors();

    expect($strangersLine->fresh()->handed_over_quantity)->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->where('subject_id', $order->getKey())->count())->toBe(0);
});

it('demands the age confirmation for 16 and 18 goods and only then hands them over (D-COM-33)', function (): void {
    $brand = fulfillmentBrand();
    $admin = pickupCodeActAs($brand);
    $eventId = (string) Str::ulid();
    [$beer, $beerLine] = pickupCodePaidOrder($brand, User::factory()->create(), 4, eventId: $eventId, productAttributes: ['age_restriction' => AgeRestriction::From16]);
    $url = pickupConsoleUrl($brand, $eventId, "/orders/{$beer->getKey()}/hand-over");
    $lines = [['orderLineId' => (string) $beerLine->getKey(), 'quantity' => 4]];

    $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))->post($url, ['lines' => $lines])
        ->assertSessionHasErrors('handover');
    expect(pickupConsoleError())->toContain('at least 16 years old');
    $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))->post($url, ['lines' => $lines, 'ageConfirmed' => false])
        ->assertSessionHasErrors(['handover']);

    expect($beerLine->fresh()->handed_over_quantity)->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->count())->toBe(0);

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['order' => (string) $beer->getKey()]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selected.minimumAge', 16)
            ->where('selected.lines.0.minimumAge', 16));

    $this->actingAs($admin)->from(pickupConsoleUrl($brand, $eventId))->post($url, ['lines' => $lines, 'ageConfirmed' => true])
        ->assertSessionHasNoErrors();

    expect($beerLine->fresh()->fulfillment_status)->toBe(FulfillmentStatus::HandedOver)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->sole()->context['age_confirmed'])->toBeTrue();
});

it('marks lines prepared one by one or all at once, audited, and refuses what cannot be', function (): void {
    $brand = fulfillmentBrand();
    $admin = pickupCodeActAs($brand);
    $eventId = (string) Str::ulid();
    fulfillmentPickupPoint($eventId);
    $club = fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId);
    $fritz = fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId, ['name' => 'Fritz-Kola']);
    $buyer = User::factory()->create();
    [$order, $clubLine] = pickupConsolePaidOrder($brand, $buyer, $club, 3);

    // A second goods line on the same order, as a cart of two products would place it.
    $fritzLine = OrderLine::factory()->forOrder($order)->create([
        'position' => 5, 'label' => 'Fritz-Kola', 'settles_kind' => 'product', 'settles_ref' => $fritz->getKey(),
        'quantity' => 2, 'fulfillment_status' => FulfillmentStatus::Paid,
    ]);
    $url = pickupConsoleUrl($brand, $eventId, "/orders/{$order->getKey()}/prepare");
    $page = pickupConsoleUrl($brand, $eventId);

    // One line by its id.
    $this->actingAs($admin)->from($page)->post($url, ['orderLineIds' => [(string) $clubLine->getKey()]])->assertSessionHasNoErrors();
    expect($clubLine->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Prepared)
        ->and($fritzLine->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Paid);

    // The same again is no error and announces nothing.
    $this->actingAs($admin)->from($page)->post($url, ['orderLineIds' => [(string) $clubLine->getKey()]])->assertSessionHasNoErrors();
    expect(AuditLogEntry::query()->where('action', 'commerce.order-line.prepared')->count())->toBe(1);

    // All: what is not packed yet.
    $this->actingAs($admin)->from($page)->post($url, [])->assertSessionHasNoErrors();
    expect($fritzLine->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Prepared)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.prepared')->orderBy('created_at')->get()->pluck('actor_user_id')->unique()->all())->toBe([$admin->getKey()])
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.prepared')->count())->toBe(2);

    // Nothing left to pack says so; a line of another order is no line of this one.
    $this->actingAs($admin)->from($page)->post($url, [])->assertSessionHasErrors('handover');
    expect(pickupConsoleError())->toContain('prepared already');
    $this->actingAs($admin)->from($page)->post($url, ['orderLineIds' => [(string) Str::ulid()]])->assertSessionHasErrors('handover');
    expect(pickupConsoleError())->toContain('does not belong');

    // A line that already left cannot be packed again.
    app(HandOverLines::class)->handle($order, [(string) $clubLine->getKey() => 3]);
    $this->actingAs($admin)->from($page)->post($url, ['orderLineIds' => [(string) $clubLine->getKey()]])->assertSessionHasErrors('handover');
    expect(pickupConsoleError())->toContain('already been handed over');
});

it('keeps every screen and every move behind the shop-management capability (D-COM-31)', function (): void {
    ['brand' => $brand, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();
    [$order, $line] = $orders['paid'];
    $viewer = pickupCodeActAs($brand, ['platform.access-admin', 'commerce.view-products', 'commerce.view-orders']);
    $page = pickupConsoleUrl($brand, $eventId);

    $this->actingAs($viewer)->get($page)->assertForbidden();
    $this->actingAs($viewer)->get(pickupConsoleUrl($brand, $eventId, '/picking-list'))->assertForbidden();
    $this->actingAs($viewer)->get(pickupConsoleUrl($brand, $eventId, '/picking-list.csv'))->assertForbidden();
    $this->actingAs($viewer)->post(pickupConsoleUrl($brand, $eventId, "/orders/{$order->getKey()}/prepare"))->assertForbidden();
    $this->actingAs($viewer)->post(pickupConsoleUrl($brand, $eventId, "/orders/{$order->getKey()}/hand-over"), [
        'lines' => [['orderLineId' => (string) $line->getKey(), 'quantity' => 1]],
    ])->assertForbidden();

    expect($line->fresh()->handed_over_quantity)->toBe(0)
        ->and($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Paid)
        ->and(AuditLogEntry::query()->where('action', 'like', 'commerce.order-line.%')->count())->toBe(3)
        ->and(AuditLogEntry::query()->where('action', 'commerce.picking-list.exported')->count())->toBe(0);
});

it('shows and changes nothing of a brand outside the console, even for the same event id', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId] = pickupConsoleCounter();

    $otherOperator = Operator::factory()->create();
    $other = Brand::factory()->create(['operator_id' => $otherOperator->getKey()]);
    $foreign = Order::factory()->make(['status' => OrderStatus::Paid, 'fulfillment_type' => FulfillmentType::PickupAtEvent, 'event_id' => $eventId]);
    $foreign->brand_id = $other->getKey();
    $foreign->pickup_code = 'ZZZZ-ZZZZ';
    $foreign->paid_at = now();
    $foreign->save();
    $foreignLine = OrderLine::factory()->forOrder($foreign)->make(['settles_kind' => 'product', 'settles_ref' => (string) Str::ulid(), 'fulfillment_status' => FulfillmentStatus::Paid, 'quantity' => 2]);
    $foreignLine->brand_id = $other->getKey();
    $foreignLine->save();

    $page = pickupConsoleUrl($brand, $eventId);

    $this->actingAs($admin)->get($page)->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->where('counts.all', 4)
        ->where('orders', fn ($rows): bool => ! collect($rows)->pluck('orderId')->contains((string) $foreign->getKey())));
    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['search' => 'ZZZZ-ZZZZ', 'status' => 'all']))
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('counts.all', 0)->where('selected', null));
    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['order' => (string) $foreign->getKey()]))
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('selected', null));

    $this->actingAs($admin)->post(pickupConsoleUrl($brand, $eventId, "/orders/{$foreign->getKey()}/prepare"))->assertNotFound();
    $this->actingAs($admin)->post(pickupConsoleUrl($brand, $eventId, "/orders/{$foreign->getKey()}/hand-over"), [
        'lines' => [['orderLineId' => (string) $foreignLine->getKey(), 'quantity' => 1]],
    ])->assertNotFound();

    // An order of the brand's own, asked for under another event, is not found either.
    $order = Order::withoutBrandScope()->where('event_id', $eventId)->where('brand_id', $brand->getKey())->firstOrFail();
    $this->actingAs($admin)->post(pickupConsoleUrl($brand, (string) Str::ulid(), "/orders/{$order->getKey()}/prepare"))->assertNotFound();

    expect($foreignLine->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Paid);
});

it('names a missing or ambiguous pickup point instead of failing', function (): void {
    $brand = fulfillmentBrand();
    $admin = pickupCodeActAs($brand);
    $without = (string) Str::ulid();
    $competing = (string) Str::ulid();
    // Rows first: a console request leaves no brand in the context to stamp them with.
    fulfillmentPickupPoint($competing, 'Infopoint');
    fulfillmentPickupPoint($competing, 'Foyer');

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $without))->assertOk()
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('pickupPoint.state', 'none')->where('counts.all', 0)->has('orders', 0));

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $competing))
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('pickupPoint.state', 'several')->where('pickupPoint.names', ['Foyer', 'Infopoint']));
});

it('limits the list to a page and says there is more', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'orders' => $orders] = pickupConsoleCounter();

    // Fifty is the smallest page the console takes, so only a bigger event truncates:
    // fifty-three more orders on the same event, written as rows (the arithmetic is the list's, not the cart's).
    [$template, $templateLine] = $orders['paid'];

    foreach (range(1, 53) as $n) {
        $copy = $template->replicate(['pickup_code', 'id']);
        $copy->brand_id = $brand->getKey();
        $copy->pickup_code = sprintf('BULK-%04d', $n);
        $copy->settles_id = (string) Str::ulid();
        $copy->request_key = (string) Str::ulid();
        $copy->save();
        $line = $templateLine->replicate(['id', 'order_id']);
        $line->brand_id = $brand->getKey();
        $line->order_id = $copy->getKey();
        $line->save();
    }

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('counts.open', 56)
            ->where('truncated', true)
            ->where('limit', 50)
            ->has('orders', 50));

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, query: ['limit' => 100]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('truncated', false)->where('limit', 100)->has('orders', 56));
});

/**
 * @return array<string, list<string>> product label => cells of its CSV row
 */
function pickupConsoleCsvRows(string $csv): array
{
    $lines = array_values(array_filter(preg_split('/\r?\n/', ltrim($csv, "\xEF\xBB\xBF")) ?: [], fn (string $line): bool => $line !== ''));
    $rows = [];

    foreach ($lines as $line) {
        $cells = str_getcsv($line, ';', '"', '\\');
        $rows[$cells[0]] = $cells;
    }

    return $rows;
}

it('adds the goods up per variant on the picking list and the CSV says the same', function (): void {
    ['brand' => $brand, 'admin' => $admin, 'eventId' => $eventId, 'variant' => $variant, 'orders' => $orders] = pickupConsoleCounter();

    // A refund took one unit of the unpacked order and one deposit unit back.
    CreditNoteLine::factory()->create(['order_line_id' => $orders['paid'][1]->getKey(), 'quantity' => 1]);
    $depositLine = OrderLine::query()->where('order_id', $orders['paid'][0]->getKey())->where('settles_kind', 'deposit')->sole();
    CreditNoteLine::factory()->create(['order_line_id' => $depositLine->getKey(), 'quantity' => 1, 'line_net' => '0.50', 'line_tax' => '0.10']);

    // A second variant: age-restricted, no deposit, sold once.
    $beer = fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId, ['name' => 'Radler', 'age_restriction' => AgeRestriction::From16]);
    pickupConsolePaidOrder($brand, User::factory()->create(), $beer, 2);

    $deposit = '0.00';

    foreach (OrderLine::query()->whereIn('order_id', collect($orders)->map(fn (array $pair) => $pair[0]->getKey()))->where('settles_kind', 'deposit')->get() as $line) {
        $deposit = bcadd($deposit, (string) $line->line_gross, 2);
    }

    $deposit = bcsub($deposit, '0.60', 2);

    $expectedClub = [
        // 5 + 4 + 5 + 3 asked for after the refund; 4 + 5 + 3 packed or handed over; 5 still to pack; 2 + 3 gone.
        'total' => 17, 'prepared' => 12, 'open' => 5, 'handedOver' => 5, 'depositGross' => $deposit,
    ];

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, '/picking-list'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/pickups/PickingList')
            ->where('eventId', $eventId)
            ->where('orderCount', 5)
            ->where('pickupPoint.names', ['Infopoint'])
            ->has('rows', 2)
            ->where('rows', function ($rows) use ($variant, $beer, $expectedClub): bool {
                $rows = collect($rows)->keyBy('variantId');
                $club = $rows[(string) $variant->getKey()];
                $radler = $rows[(string) $beer->getKey()];

                return collect($expectedClub)->every(fn ($value, string $key): bool => $club[$key] === $value)
                    && $club['currency'] === 'EUR'
                    && $club['total'] === $club['prepared'] + $club['open']
                    && $radler['total'] === 2 && $radler['prepared'] === 0 && $radler['open'] === 2
                    && $radler['handedOver'] === 0 && $radler['depositGross'] === null;
            }));

    $response = $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, '/picking-list.csv'));
    $response->assertOk();
    expect((string) $response->headers->get('content-type'))->toContain('text/csv')
        ->and((string) $response->headers->get('content-disposition'))->toContain('picking-list-'.$eventId.'.csv');

    $rows = pickupConsoleCsvRows($response->streamedContent());
    $clubRow = collect($rows)->first(fn (array $cells): bool => str_starts_with($cells[0], 'Club Mate'));
    $radlerRow = collect($rows)->first(fn (array $cells): bool => str_starts_with($cells[0], 'Radler'));

    expect($rows)->toHaveCount(3)
        ->and(array_slice($clubRow, 2, 4))->toBe(['17', '12', '5', '5'])
        // German Excel reads a decimal comma.
        ->and($clubRow[6])->toBe(str_replace('.', ',', $deposit))
        ->and($clubRow[7])->toBe('EUR')
        ->and(array_slice($radlerRow, 2, 4))->toBe(['2', '0', '2', '0'])
        ->and($radlerRow[6])->toBe('');

    // The download is recorded: who, which event, how many rows — never a row.
    $audit = AuditLogEntry::query()->where('action', 'commerce.picking-list.exported')->sole();
    expect($audit->actor_user_id)->toBe($admin->getKey())
        ->and($audit->subject_id)->toBe($eventId)
        ->and($audit->brand_id)->toBe($brand->getKey())
        ->and($audit->context)->toBe(['orders' => 5, 'rows' => 2]);
});

it('streams only the header for an event without a pickup order and records nothing', function (): void {
    $brand = fulfillmentBrand();
    $admin = pickupCodeActAs($brand);
    $eventId = (string) Str::ulid();

    $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, '/picking-list'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('orderCount', 0)->has('rows', 0));

    $csv = $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, '/picking-list.csv'))->streamedContent();

    expect(pickupConsoleCsvRows($csv))->toHaveCount(1)
        ->and(AuditLogEntry::query()->where('action', 'commerce.picking-list.exported')->count())->toBe(0);
});

it('guards the CSV against formulas in a product name', function (): void {
    $brand = fulfillmentBrand();
    $admin = pickupCodeActAs($brand);
    $eventId = (string) Str::ulid();
    fulfillmentPickupPoint($eventId);
    $variant = fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId, ['name' => '=HYPERLINK("http://evil.example")']);
    pickupConsolePaidOrder($brand, User::factory()->create(), $variant, 1);

    $csv = $this->actingAs($admin)->get(pickupConsoleUrl($brand, $eventId, '/picking-list.csv'))->streamedContent();

    expect($csv)->toContain("'=HYPERLINK");
});

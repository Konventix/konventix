<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\ApplyCouponCode;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\ReserveCouponRedemptions;
use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\CouponRedeemed;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Exceptions\CouponRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\NoPaymentSettlementAdapter;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;

/**
 * Coupons at checkout (spec §6 "Reservation at checkout", §7, §8): the code
 * is reserved under the coupon → code lock inside the order's transaction,
 * the last use goes to one buyer, a refused code sends the buyer back to the
 * cart, and a cart a coupon took to zero settles without a provider.
 *
 * Helper names prefixed `couponCheckout*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function couponCheckoutVariant(): ProductVariant
{
    $product = Product::factory()->published()->create(['unit_amount_net' => '10.00']);

    return ProductVariant::factory()->for($product, 'product')->withCapacity(10)->create();
}

/**
 * 2 × 10.00 net of a shop variant (position 1) and, unless left out, one
 * 50.00 net registration (position 2). 19 % on both: 83.30 gross.
 *
 * @return array{0: Cart, 1: ProductVariant}
 */
function couponCheckoutCart(string $payerUserId, bool $withRegistration = true): array
{
    $variant = couponCheckoutVariant();
    $cart = Cart::factory()->forPayer($payerUserId)->create();

    CartLine::factory()->forCart($cart)->create([
        'kind' => CartLineKind::Product,
        'ref_id' => $variant->getKey(),
        'label' => 'Con Shirt',
        'quantity' => 2,
        'unit_amount_net' => '10.00',
        'position' => 1,
    ]);

    if ($withRegistration) {
        CartLine::factory()->forCart($cart)->registration()->create([
            'label' => 'Weekend Ticket',
            'quantity' => 1,
            'unit_amount_net' => '50.00',
            'position' => 2,
            'binding_context' => [
                'event_id' => (string) Str::ulid(),
                'registration_type_ids' => [(string) Str::ulid()],
            ],
        ]);
    }

    return [$cart->fresh(), $variant];
}

/**
 * @param  array<string, mixed>  $coupon
 */
function couponCheckoutCode(string $code, CouponKind $kind, string $value, array $coupon = []): CouponCode
{
    $model = Coupon::factory()->create([
        'name' => $code,
        'kind' => $kind,
        'value' => $value,
        'combinable' => true,
        'starts_at' => now()->subDay(),
        'ends_at' => null,
        ...$coupon,
    ]);

    return CouponCode::factory()->create([
        'coupon_id' => $model->getKey(),
        'code' => $code,
        'owner_user_id' => null,
        'max_uses' => null,
    ]);
}

function couponCheckoutLegalTexts(): void
{
    foreach ([['terms', 'Terms of Participation'], ['withdrawal', 'Withdrawal Information']] as [$slug, $name]) {
        $policy = Policy::factory()->operatorWide()->create(['slug' => $slug, 'name' => $name]);
        PolicyVersion::factory()->for($policy)->operatorWide()->published()->create([
            'version' => $slug.'-v1',
            'requires_consent' => $slug === 'terms',
        ]);
    }
}

/**
 * Every statement one closure executed, lower-cased, in order — the
 * #233 way of asserting a lock order (`CartLockOrderTest` says why a real
 * two-connection race is not the test).
 *
 * @return list<string>
 */
function couponCheckoutQueryLog(Closure $work): array
{
    $statements = [];

    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    $work();

    return $statements;
}

/**
 * @param  list<string>  $statements
 * @param  Closure(string): bool  $matches
 */
function couponCheckoutFirst(array $statements, Closure $matches): ?int
{
    foreach ($statements as $index => $sql) {
        if ($matches($sql)) {
            return $index;
        }
    }

    return null;
}

it('reserves the applied code at checkout and writes the discount onto the lines it lands on', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    $code = couponCheckoutCode('TENOFF', CouponKind::Percent, '10.00');

    expect(app(ApplyCouponCode::class)->handle($cart, 'tenoff')->isValid())->toBeTrue();

    app(PlaceOrderFromCart::class)->handle($cart, cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->where('settles_id', $cart->getKey())->sole();

    // 10 % of 20.00 and of 50.00 net: 63.00 net, 11.97 VAT, 74.97 gross.
    expect($order->total_net)->toBe('63.00')
        ->and($order->total_tax)->toBe('11.97')
        ->and($order->total_gross)->toBe('74.97');

    $lines = OrderLine::query()->where('order_id', $order->getKey())->orderBy('position')->get();

    // The list price stays on the line; the discount is its allowance (D-CPN-09).
    expect($lines[0]->unit_amount_net)->toBe('10.00')
        ->and($lines[0]->discount_net)->toBe('2.00')
        ->and($lines[0]->line_net)->toBe('18.00')
        ->and($lines[0]->line_gross)->toBe('21.42')
        ->and($lines[1]->unit_amount_net)->toBe('50.00')
        ->and($lines[1]->discount_net)->toBe('5.00')
        ->and($lines[1]->line_gross)->toBe('53.55');

    $redemption = CouponRedemption::query()->sole();

    expect($redemption->state)->toBe(CouponRedemptionState::Reserved)
        ->and($redemption->order_id)->toBe($order->getKey())
        ->and($redemption->coupon_id)->toBe($code->coupon_id)
        ->and($redemption->coupon_code_id)->toBe($code->getKey())
        ->and($redemption->payer_user_id)->toBe($user->getKey())
        ->and($redemption->discount_net)->toBe('7.00')
        // 23.80 − 21.42 and 59.50 − 53.55: the gross the buyer did not pay.
        ->and($redemption->discount_gross)->toBe('8.33')
        ->and($redemption->currency)->toBe('EUR');

    $rows = OrderLineDiscount::query()->orderBy('discount_net')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('order_line_id')->all())->toBe([$lines[0]->getKey(), $lines[1]->getKey()])
        ->and($rows->pluck('coupon_redemption_id')->unique()->all())->toBe([$redemption->getKey()])
        ->and($rows->pluck('discount_gross')->all())->toBe(['2.38', '5.95']);
});

it('prices the same cart to the same gross per code in the cart view and in the reservation (one cumulative split)', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    // Five stacked codes on both lines: percentages and amounts whose gross shares
    // round differently line by line.
    couponCheckoutCode('PCT10', CouponKind::Percent, '10.00');
    couponCheckoutCode('PCT07', CouponKind::Percent, '7.00');
    couponCheckoutCode('UNIT37', CouponKind::AmountPerUnit, '0.37');
    couponCheckoutCode('UNIT01', CouponKind::AmountPerUnit, '0.01');
    couponCheckoutCode('ORDER9', CouponKind::AmountPerOrder, '0.99');

    foreach (['pct10', 'pct07', 'unit37', 'unit01', 'order9'] as $code) {
        expect(app(ApplyCouponCode::class)->handle($cart->fresh(), $code)->isValid())->toBeTrue();
    }

    $priced = app(CartPricing::class)->price($cart->fresh());

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->where('settles_id', $cart->getKey())->sole();
    $orderLines = OrderLine::query()->where('order_id', $order->getKey())->orderBy('position')->get();
    $redemptions = CouponRedemption::query()->get()->keyBy(fn (CouponRedemption $row): string => (string) $row->coupon_id);

    expect($redemptions)->toHaveCount(5);

    $reduction = '0.00';

    foreach ($priced->lines as $index => $line) {
        foreach ($redemptions as $couponId => $redemption) {
            $row = OrderLineDiscount::query()
                ->where('order_line_id', $orderLines[$index]->getKey())
                ->where('coupon_redemption_id', $redemption->getKey())
                ->first();

            expect($row?->discount_gross ?? '0.00')->toBe($priced->discountGrossFor($couponId, $line->key));
        }
    }

    foreach ($redemptions as $couponId => $redemption) {
        expect($redemption->discount_gross)->toBe($priced->discountGrossForCoupon($couponId));
        $reduction = bcadd($reduction, $redemption->discount_gross, 2);
    }

    expect($reduction)->toBe(bcsub($priced->subtotalGross, $order->total_gross, 2));
});

it('locks the coupon, then its code, before it writes a redemption (#233 order)', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    couponCheckoutCode('TENOFF', CouponKind::Percent, '10.00', ['max_uses' => 5]);
    app(ApplyCouponCode::class)->handle($cart, 'TENOFF');
    $account = cartCheckoutAccount();

    $statements = couponCheckoutQueryLog(fn () => app(PlaceOrderFromCart::class)->handle(
        $cart,
        $account,
        cartCheckoutReturnUrl(),
        cartCheckoutBillingParty($user),
    ));

    $couponLock = couponCheckoutFirst($statements, fn (string $sql): bool => str_starts_with($sql, 'select')
        && str_contains($sql, 'from "coupons"')
        && str_contains($sql, 'for update'));
    $codeLock = couponCheckoutFirst($statements, fn (string $sql): bool => str_starts_with($sql, 'select')
        && str_contains($sql, 'from "coupon_codes"')
        && str_contains($sql, 'for update'));
    $insert = couponCheckoutFirst($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into "coupon_redemptions"'));

    expect($couponLock)->not->toBeNull()
        ->and($codeLock)->not->toBeNull()
        ->and($insert)->not->toBeNull()
        ->and($couponLock)->toBeLessThan($codeLock)
        ->and($codeLock)->toBeLessThan($insert);
});

it('gives the last use to one buyer: a reservation priced before the other one landed is refused under the lock', function (): void {
    paidInvoiceBrand();
    $first = User::factory()->create();
    $second = User::factory()->create();
    [$firstCart] = couponCheckoutCart($first->getKey());
    [$secondCart] = couponCheckoutCart($second->getKey());
    couponCheckoutCode('LASTONE', CouponKind::Percent, '10.00', ['max_uses' => 1]);
    app(ApplyCouponCode::class)->handle($firstCart, 'LASTONE');
    app(ApplyCouponCode::class)->handle($secondCart, 'LASTONE');

    // Both buyers saw the code as valid — exactly the window the lock decides.
    $secondPriced = app(CartPricing::class)->price($secondCart);
    expect($secondPriced->appliedCodes)->toHaveCount(1);

    app(PlaceOrderFromCart::class)->handle($firstCart, cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($first));

    $secondOrder = Order::factory()->forPayer($second->getKey())->settles('cart', $secondCart->getKey())->create();
    $map = [];

    foreach ($secondCart->lines()->get()->values() as $index => $cartLine) {
        $map[$cartLine->getKey()] = OrderLine::factory()->forOrder($secondOrder)->create(['position' => $index + 1])->getKey();
    }

    try {
        app(ReserveCouponRedemptions::class)->handle($secondOrder, $secondPriced->pricing, $secondPriced->appliedCodes, $map);
        $this->fail('The second reservation of the last use went through.');
    } catch (CouponRefusedException $refused) {
        expect($refused->couponCode)->toBe('LASTONE')
            ->and($refused->refusal)->toBe(CouponRefusal::Exhausted);
    }

    expect(CouponRedemption::query()->counting()->count())->toBe(1)
        ->and(CouponRedemption::query()->sole()->payer_user_id)->toBe($first->getKey())
        ->and(OrderLineDiscount::query()->whereIn('order_line_id', array_values($map))->count())->toBe(0);
});

it('sends a buyer whose code ran out back to the cart, names the code, and places nothing', function (): void {
    paidInvoiceBrand();
    $first = User::factory()->create();
    $second = User::factory()->create();
    [$firstCart] = couponCheckoutCart($first->getKey());
    [$secondCart] = couponCheckoutCart($second->getKey());
    couponCheckoutCode('LASTONE', CouponKind::Percent, '10.00', ['max_uses' => 1]);
    app(ApplyCouponCode::class)->handle($firstCart, 'LASTONE');
    app(ApplyCouponCode::class)->handle($secondCart, 'LASTONE');
    $account = cartCheckoutAccount();

    app(PlaceOrderFromCart::class)->handle($firstCart, $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($first));

    test()->actingAs($second)->post('/cart/choose', ['account' => $account->getKey()])->assertRedirect('/cart/confirm');

    test()->actingAs($second)
        ->post('/cart/checkout', ['account' => $account->getKey()])
        ->assertRedirect('/cart')
        ->assertSessionHas('inertia.flash_data.toast.message', fn (string $message): bool => str_contains($message, 'LASTONE'));

    // Nobody is charged more than the confirm page showed (spec §6).
    expect(Order::query()->where('payer_user_id', $second->getKey())->count())->toBe(0);
});

it('reserves once when the same checkout is retried', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    couponCheckoutCode('TENOFF', CouponKind::Percent, '10.00');
    app(ApplyCouponCode::class)->handle($cart, 'TENOFF');
    $account = cartCheckoutAccount();

    app(PlaceOrderFromCart::class)->handle($cart, $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    expect(Order::query()->count())->toBe(1)
        ->and(CouponRedemption::query()->count())->toBe(1)
        ->and(OrderLineDiscount::query()->count())->toBe(2);
});

it('completes a cart a coupon took to zero without a provider, collecting the consents (spec §8)', function (): void {
    Event::fake([OrderPaid::class, OrderLineSettled::class]);
    paidInvoiceBrand();
    couponCheckoutLegalTexts();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    couponCheckoutCode('FREE', CouponKind::Percent, '100.00');
    app(ApplyCouponCode::class)->handle($cart, 'FREE');

    // No account is connected at all: a €0 cart needs none.
    test()->actingAs($user)
        ->post('/cart/choose', ['account' => SettlementAccount::PROVIDER_NONE])
        ->assertRedirect('/cart/confirm');

    test()->actingAs($user)
        ->get('/cart/confirm')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Confirm')
            ->where('account', null)
            ->where('zeroTotal', true)
            ->where('consentSlots.0.props.required', true));

    $response = test()->actingAs($user)
        ->post('/cart/checkout', ['account' => SettlementAccount::PROVIDER_NONE, 'accept_terms' => true]);

    $order = Order::query()->sole();
    $response->assertRedirectContains('/my/orders/'.$order->getKey());

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->total_gross)->toBe('0.00');

    $payment = Payment::query()->where('order_id', $order->getKey())->sole();

    expect($payment->provider)->toBe(SettlementAccount::PROVIDER_NONE)
        ->and($payment->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->amount)->toBe('0.00')
        ->and($payment->settlement_account_id)->toBeNull();

    // As for any paid order (D-CPN-12): Registration confirms off these.
    Event::assertDispatched(OrderPaid::class, fn (OrderPaid $event): bool => $event->orderId === $order->getKey()
        && $event->settlementMethod === SettlementAccount::PROVIDER_NONE
        && $event->amountPaid === '0.00');
    Event::assertDispatched(OrderLineSettled::class, 2);

    $consents = Consent::query()->where('subject_id', $user->getKey())->get();

    expect($consents)->toHaveCount(2)
        ->and($consents->map(fn (Consent $consent): mixed => $consent->binding_context['settlement_provider'])->unique()->values()->all())
        ->toBe([SettlementAccount::PROVIDER_NONE])
        ->and($consents->map(fn (Consent $consent): mixed => $consent->binding_context['order_id'])->unique()->values()->all())
        ->toBe([$order->getKey()]);
});

it('refuses "no payment needed" for a cart that still costs money', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());

    test()->actingAs($user)
        ->post('/cart/choose', ['account' => SettlementAccount::PROVIDER_NONE])
        ->assertSessionHasErrors('account');

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart, null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user)))
        ->toThrow(CartCheckoutRefusedException::class);

    expect(Order::query()->count())->toBe(0);
});

it('confirms a free cart order as paid, with no reservation window and no pay link', function (): void {
    Queue::fake()->except(CallQueuedListener::class);
    Storage::fake('invoices');
    Mail::fake();
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->getKey());
    [$cart] = couponCheckoutCart($payer->getKey(), withRegistration: false);
    couponCheckoutCode('FREE', CouponKind::Percent, '100.00');
    app(ApplyCouponCode::class)->handle($cart, 'FREE');

    app(PlaceOrderFromCart::class)->handle($cart, null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($payer));

    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job): bool {
        $payload = $job->message->payload->toArray();

        return $job->message->templateKey === 'commerce.order-confirmation'
            && $payload['paid'] === true
            && $payload['reservationUntil'] === null
            && $payload['payUrl'] === null;
    });
});

it('leaves a line a coupon took to zero out of the Stripe session and names the codes on the others', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart, $variant] = couponCheckoutCart($user->getKey());
    $merch = couponCheckoutCode('MERCH', CouponKind::Percent, '100.00');
    CouponTarget::factory()->create([
        'coupon_id' => $merch->coupon_id,
        'kind' => CouponTargetKind::ProductVariant,
        'target_id' => $variant->getKey(),
    ]);
    couponCheckoutCode('TENOFF', CouponKind::Percent, '10.00');
    app(ApplyCouponCode::class)->handle($cart, 'MERCH');
    app(ApplyCouponCode::class)->handle($cart, 'TENOFF');

    app(PlaceOrderFromCart::class)->handle($cart, cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    /** @var CartCheckoutTestFakeStripe $stripe */
    $stripe = app(StripeApi::class);
    $items = $stripe->sessions[0]['line_items'];

    // The shirt costs nothing; only the ticket is charged — 50.00 less
    // 10 % is 45.00 net, 53.55 gross. The total is unchanged by the omission.
    expect($items)->toHaveCount(1)
        ->and($items[0]['price_data']['unit_amount'])->toBe(5355)
        ->and($items[0]['price_data']['product_data']['name'])->toBe('Weekend Ticket')
        ->and($items[0]['price_data']['product_data']['description'])->toContain('TENOFF')
        ->and(Order::query()->sole()->total_gross)->toBe('53.55');
});

it('registers the no-payment adapter for `none`, which refunds nothing and is labelled for the payer', function (): void {
    $adapter = app(SettlementAdapterRegistry::class)->forProvider(SettlementAccount::PROVIDER_NONE);

    expect($adapter)->toBeInstanceOf(NoPaymentSettlementAdapter::class)
        ->and(ProviderLabels::labelFor(SettlementAccount::PROVIDER_NONE))->toBe('No payment needed');
});

it('locks several coupons and then several codes in key order, whichever order they were applied in (#443)', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    // Created low-id first, applied high-id first: the locks must follow the
    // ids, not the cart — the order two checkouts sharing coupons agree on.
    $low = couponCheckoutCode('LOWID', CouponKind::Percent, '10.00');
    $high = couponCheckoutCode('HIGHID', CouponKind::AmountPerOrder, '2.00');
    expect($low->coupon_id < $high->coupon_id)->toBeTrue()->and($low->getKey() < $high->getKey())->toBeTrue();
    app(ApplyCouponCode::class)->handle($cart, 'HIGHID');
    app(ApplyCouponCode::class)->handle($cart->fresh(), 'LOWID');
    $account = cartCheckoutAccount();

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        $sql = strtolower($query->sql);

        if (str_starts_with($sql, 'select') && str_contains($sql, 'for update') && (str_contains($sql, 'from "coupons"') || str_contains($sql, 'from "coupon_codes"'))) {
            $locks[] = ['sql' => $sql, 'bindings' => $query->bindings];
        }
    });

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    expect($locks)->toHaveCount(2)
        ->and($locks[0]['sql'])->toContain('from "coupons"')->toContain('order by "id" asc')
        ->and($locks[1]['sql'])->toContain('from "coupon_codes"')->toContain('order by "id" asc')
        ->and(CouponRedemption::query()->counting()->count())->toBe(2);
});

it('refuses a coupon that was switched off after the confirm page, under the lock, and writes nothing (#443)', function (string $switchOff): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    $code = couponCheckoutCode('SWITCHED', CouponKind::Percent, '10.00');
    app(ApplyCouponCode::class)->handle($cart, 'SWITCHED');
    $priced = app(CartPricing::class)->price($cart->fresh());
    expect($priced->appliedCodes)->toHaveCount(1);

    // The organiser throws the switch between the preview and the reservation.
    $switchOff === 'coupon'
        ? $code->coupon->forceFill(['disabled_at' => now()])->save()
        : $code->forceFill(['disabled_at' => now()])->save();

    $order = Order::factory()->forPayer($user->getKey())->settles('cart', $cart->getKey())->create();
    $map = [];

    foreach ($cart->lines()->get()->values() as $index => $cartLine) {
        $map[$cartLine->getKey()] = OrderLine::factory()->forOrder($order)->create(['position' => $index + 1])->getKey();
    }

    try {
        app(ReserveCouponRedemptions::class)->handle($order, $priced->pricing, $priced->appliedCodes, $map);
        $this->fail('A switched-off code was reserved.');
    } catch (CouponRefusedException $refused) {
        expect($refused->couponCode)->toBe('SWITCHED')->and($refused->refusal)->toBe(CouponRefusal::Disabled);
    }

    expect(CouponRedemption::query()->count())->toBe(0)
        ->and(OrderLineDiscount::query()->count())->toBe(0);
})->with(['the coupon' => ['coupon'], 'the code' => ['code']]);

it('spends the use of a €0 order once, however often its OrderPaid is replayed (#443)', function (): void {
    Event::fake([CouponRedeemed::class]);
    paidInvoiceBrand();
    couponCheckoutLegalTexts();
    $user = User::factory()->create();
    [$cart] = couponCheckoutCart($user->getKey());
    couponCheckoutCode('FREE', CouponKind::Percent, '100.00');
    app(ApplyCouponCode::class)->handle($cart, 'FREE');

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->sole();
    $redemption = CouponRedemption::query()->sole();
    $spentAt = $redemption->spent_at;

    expect($order->total_gross)->toBe('0.00')
        ->and($redemption->state)->toBe(CouponRedemptionState::Spent);

    for ($i = 0; $i < 2; $i++) {
        event(new OrderPaid($order->getKey(), $order->brand_id, 'cart', $cart->getKey(), '0.00', 'EUR', now()->toIso8601String(), SettlementAccount::PROVIDER_NONE));
    }

    Event::assertDispatchedTimes(CouponRedeemed::class, 1);
    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Spent)
        ->and($redemption->fresh()->spent_at->equalTo($spentAt))->toBeTrue()
        ->and(CouponRedemption::query()->count())->toBe(1);
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\ApplyCouponCode;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\ExpireRegistrationOrders;
use Konventix\Commerce\Actions\GiveCouponUseBack;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Actions\SpendCouponRedemptions;
use Konventix\Commerce\Actions\WithdrawRegistrationPayable;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission as CommercePermission;
use Konventix\Commerce\Events\CouponRedeemed;
use Konventix\Commerce\Events\CouponRedemptionReleased;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Events\WaitlistOfferExpired;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Spatie\Permission\PermissionRegistrar;

/**
 * A use's life (spec §7): reserved at placement, spent when the order is
 * paid, released when the order never got paid, was refunded whole or was
 * cancelled after a reversal — and given back by hand. Each transition is
 * driven by its real trigger event.
 *
 * Helper names prefixed `couponLifecycle*` — Pest helpers are
 * process-global (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $attributes
 */
function couponLifecycleRedemption(array $attributes = []): CouponRedemption
{
    $coupon = Coupon::factory()->create([
        'name' => 'Summer LAN',
        'kind' => CouponKind::AmountPerOrder,
        'value' => '5.00',
        'combinable' => true,
        'starts_at' => now()->subDay(),
    ]);
    $code = CouponCode::factory()->create([
        'coupon_id' => $coupon->getKey(),
        'code' => 'LIFE'.Str::upper(Str::random(6)),
    ]);

    return CouponRedemption::factory()->create([
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Reserved,
        'order_id' => null,
        'registration_id' => null,
        'waitlist_entry_id' => null,
        'discount_net' => '4.20',
        'discount_gross' => '5.00',
        'currency' => 'EUR',
        ...$attributes,
    ]);
}

/** A pending cart order with one product line — no registration to confirm. */
function couponLifecycleOrder(): Order
{
    $order = Order::factory()->settles('cart', (string) Str::ulid())->create([
        'status' => OrderStatus::Pending,
        'total_net' => '25.21',
        'total_tax' => '4.79',
        'total_gross' => '30.00',
        'currency' => 'EUR',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'settles_kind' => 'product',
        'settles_ref' => (string) Str::ulid(),
    ]);

    return $order;
}

/**
 * A console user holding `$permissions` in a resolved scope for `$brand`.
 *
 * @param  list<string>  $permissions
 */
function couponLifecycleAdmin(Brand $brand, array $permissions): User
{
    $operator = Operator::query()->findOrFail($brand->operator_id);
    $names = ['platform.access-admin', ...$permissions];

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($names as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Coupon Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($names);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->forgetCachedPermissions();

    test()->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    return $admin;
}

it('spends the reserved use when its order is paid, and says so once', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();
    Event::fake([CouponRedeemed::class]);
    $order = couponLifecycleOrder();
    $redemption = couponLifecycleRedemption(['order_id' => $order->getKey()]);
    $payment = deferredPendingPayment($order, SettlementAccount::PROVIDER_STRIPE);

    app(RecordPaymentSuccess::class)->handle($payment);
    // A replayed webhook converges on the first answer.
    app(RecordPaymentSuccess::class)->handle($payment->fresh());

    $redemption->refresh();

    expect($redemption->state)->toBe(CouponRedemptionState::Spent)
        ->and($redemption->spent_at)->not->toBeNull();

    Event::assertDispatchedTimes(CouponRedeemed::class, 1);
    Event::assertDispatched(CouponRedeemed::class, fn (CouponRedeemed $event): bool => $event->redemptionId === $redemption->getKey()
        && $event->orderId === $order->getKey()
        && $event->couponCodeId === $redemption->coupon_code_id
        && $event->discountNet === '4.20'
        && $event->discountGross === '5.00'
        && $event->currency === 'EUR');
});

it('spends the use of a €0 cart in the request that placed it', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();
    Queue::fake();
    $user = User::factory()->create();
    $product = Product::factory()->published()->create(['unit_amount_net' => '10.00']);
    $variant = ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();
    $cart = Cart::factory()->forPayer($user->getKey())->create();
    CartLine::factory()->forCart($cart)->create([
        'kind' => CartLineKind::Product,
        'ref_id' => $variant->getKey(),
        'quantity' => 1,
        'unit_amount_net' => '10.00',
        'position' => 1,
    ]);
    $coupon = Coupon::factory()->create(['kind' => CouponKind::Percent, 'value' => '100.00', 'combinable' => true, 'starts_at' => now()->subDay()]);
    CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'code' => 'FREE']);
    app(ApplyCouponCode::class)->handle($cart->fresh(), 'FREE');

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    expect(CouponRedemption::query()->sole()->state)->toBe(CouponRedemptionState::Spent);
});

it('releases the use when an order is called off without the operator keeping money (R9)', function (string $reason, CouponRedemptionState $from): void {
    $brand = paidInvoiceBrand();
    Event::fake([CouponRedemptionReleased::class]);
    $order = Order::factory()->create();
    $redemption = couponLifecycleRedemption(['order_id' => $order->getKey(), 'state' => $from]);

    event(new OrderCancelled(
        orderId: $order->getKey(),
        brandId: $brand->getKey(),
        settlesType: 'cart',
        settlesId: (string) Str::ulid(),
        cancelledByUserId: null,
        reasonCode: $reason,
        creditNoteId: null,
        cancelledAt: now()->toIso8601String(),
    ));

    $redemption->refresh();

    expect($redemption->state)->toBe(CouponRedemptionState::Released)
        ->and($redemption->released_reason)->toBe($reason)
        ->and($redemption->released_at)->not->toBeNull()
        ->and($redemption->released_by_user_id)->toBeNull();

    Event::assertDispatched(CouponRedemptionReleased::class, fn (CouponRedemptionReleased $event): bool => $event->redemptionId === $redemption->getKey()
        && $event->orderId === $order->getKey()
        && $event->reason === $reason);
})->with([
    'payment window lapsed' => [ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED, CouponRedemptionState::Reserved],
    'checkout abandoned (D-CHK-01)' => [AbandonedCheckouts::REASON, CouponRedemptionState::Reserved],
    'registration ended before payment' => [WithdrawRegistrationPayable::REASON_REGISTRATION_CANCELLED, CouponRedemptionState::Reserved],
    'cancelled after a reversal' => [CancelOrderForUnpaidReversal::REASON_REVERSAL_UNPAID, CouponRedemptionState::Spent],
]);

it('keeps the use when an order is cancelled for any other reason (R9)', function (): void {
    $brand = paidInvoiceBrand();
    $order = Order::factory()->create();
    $redemption = couponLifecycleRedemption(['order_id' => $order->getKey(), 'state' => CouponRedemptionState::Spent]);

    event(new OrderCancelled($order->getKey(), $brand->getKey(), 'cart', (string) Str::ulid(), (string) Str::ulid(), 'operator', null, now()->toIso8601String()));

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Spent);
});

it('releases a spent use on a whole refund and keeps it on a partial one (D-CPN-10)', function (): void {
    $brand = paidInvoiceBrand();
    $whole = Order::factory()->paid()->create();
    $partial = Order::factory()->paid()->create();
    $wholeUse = couponLifecycleRedemption(['order_id' => $whole->getKey(), 'state' => CouponRedemptionState::Spent]);
    $partialUse = couponLifecycleRedemption(['order_id' => $partial->getKey(), 'state' => CouponRedemptionState::Spent]);

    foreach ([[$whole, true], [$partial, false]] as [$order, $isWhole]) {
        event(new OrderRefunded(
            orderId: $order->getKey(),
            brandId: $brand->getKey(),
            settlesType: 'cart',
            settlesId: (string) Str::ulid(),
            amountRefunded: '10.00',
            currency: 'EUR',
            creditNoteId: null,
            reasonCode: 'customer-request',
            refundedAt: now()->toIso8601String(),
            whole: $isWhole,
        ));
    }

    expect($wholeUse->fresh()->state)->toBe(CouponRedemptionState::Released)
        ->and($wholeUse->fresh()->released_reason)->toBe('order_refunded')
        ->and($partialUse->fresh()->state)->toBe(CouponRedemptionState::Spent);
});

it('releases a registration\'s reservation that never reached an order when the registration ends', function (string $event): void {
    paidInvoiceBrand();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->create();
    $beforeOrder = couponLifecycleRedemption(['registration_id' => $registrationId]);
    // Attached to an order already: the order's own cancellation decides it.
    $onOrder = couponLifecycleRedemption(['registration_id' => $registrationId, 'order_id' => $order->getKey()]);

    event($event === 'cancelled'
        ? new RegistrationCancelled($registrationId, null, 'registrant-withdrew', now()->toIso8601String())
        : new RegistrationRejected($registrationId, (string) Str::ulid(), 'not-eligible', now()->toIso8601String()));

    expect($beforeOrder->fresh()->state)->toBe(CouponRedemptionState::Released)
        ->and($beforeOrder->fresh()->released_reason)->toBe('registration_'.$event)
        ->and($onOrder->fresh()->state)->toBe(CouponRedemptionState::Reserved);
})->with(['cancelled', 'rejected']);

it('releases a waitlist entry\'s reservation when its offer expires (R3)', function (): void {
    $brand = paidInvoiceBrand();
    $entryId = (string) Str::ulid();
    $redemption = couponLifecycleRedemption(['waitlist_entry_id' => $entryId]);

    event(new WaitlistOfferExpired(
        waitlistEntryId: $entryId,
        registrationTypeId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        expiredAt: now()->toIso8601String(),
    ));

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Released)
        ->and($redemption->fresh()->released_reason)->toBe('waitlist_offer_expired');
});

it('gives a spent use back by hand, keeps the row, names the operator and audits it', function (): void {
    $brand = paidInvoiceBrand();
    $order = Order::factory()->paid()->create();
    $redemption = couponLifecycleRedemption(['order_id' => $order->getKey(), 'state' => CouponRedemptionState::Spent]);
    $admin = couponLifecycleAdmin($brand, [CommercePermission::ManageCoupons->value]);

    $given = app(ActionDispatcher::class)->dispatch(GiveCouponUseBack::class, $redemption, 'Event moved, goodwill');

    expect($given->getKey())->toBe($redemption->getKey())
        ->and($given->state)->toBe(CouponRedemptionState::Released)
        ->and($given->released_reason)->toBe('Event moved, goodwill')
        ->and($given->released_by_user_id)->toBe($admin->getKey())
        ->and(CouponRedemption::query()->count())->toBe(1);

    $audit = AuditLogEntry::query()->where('action', 'commerce.coupon.use-given-back')->sole();

    expect($audit->subject_id)->toBe($redemption->getKey())
        ->and($audit->brand_id)->toBe($brand->getKey())
        ->and($audit->context['reason'])->toBe('Event moved, goodwill');
});

it('refuses to give back a reserved use that an order holds', function (): void {
    $brand = paidInvoiceBrand();
    $redemption = couponLifecycleRedemption(['order_id' => Order::factory()->create()->getKey()]);
    couponLifecycleAdmin($brand, [CommercePermission::ManageCoupons->value]);

    expect(fn () => app(ActionDispatcher::class)->dispatch(GiveCouponUseBack::class, $redemption, 'why not'))
        ->toThrow(ValidationException::class);

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Reserved);
});

it('frees a reserved use that no order holds, announces it and audits it', function (): void {
    $brand = paidInvoiceBrand();
    Event::fake([CouponRedemptionReleased::class]);
    $redemption = couponLifecycleRedemption(['order_id' => null, 'registration_id' => (string) Str::ulid()]);
    $admin = couponLifecycleAdmin($brand, [CommercePermission::ManageCoupons->value]);

    $given = app(ActionDispatcher::class)->dispatch(GiveCouponUseBack::class, $redemption, 'Waitlist entry is dead');

    expect($given->state)->toBe(CouponRedemptionState::Released)
        ->and($given->released_reason)->toBe('Waitlist entry is dead')
        ->and($given->released_by_user_id)->toBe($admin->getKey());

    Event::assertDispatched(CouponRedemptionReleased::class, fn (CouponRedemptionReleased $event): bool => $event->redemptionId === $redemption->getKey() && $event->orderId === null);

    expect(AuditLogEntry::query()->where('action', 'commerce.coupon.use-given-back')->sole()->subject_id)->toBe($redemption->getKey());
});

it('refuses GiveCouponUseBack without ManageCoupons, audited', function (): void {
    paidInvoiceBrand();
    $redemption = couponLifecycleRedemption(['state' => CouponRedemptionState::Spent, 'order_id' => Order::factory()->create()->getKey()]);

    commerceAssertDenied(GiveCouponUseBack::class, $redemption, 'nope');

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Spent);
});

it('counts uses by state and the discount granted, in cents per brand and currency (R5)', function (): void {
    $brand = $this->withBrand();

    event(new CouponRedeemed('01COUPON', '01CODE', '01REDEMPTION', '01ORDER', $brand->getKey(), '7.00', '8.33', 'EUR', now()->toIso8601String()));
    event(new CouponRedemptionReleased('01COUPON', '01CODE', '01REDEMPTION', '01ORDER', $brand->getKey(), '7.00', '8.33', 'EUR', now()->toIso8601String(), 'order_refunded'));

    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    expect($rendered)
        ->toContain('konventix_coupon_redemptions_total{brand="'.$brand->slug.'",state="spent"} 1')
        ->toContain('konventix_coupon_redemptions_total{brand="'.$brand->slug.'",state="released"} 1')
        ->toContain('konventix_coupon_discount_gross_cents_total{brand="'.$brand->slug.'",currency="EUR"} 833');
});

it('announces and counts nothing when the transaction around a spend rolls back', function (): void {
    $brand = paidInvoiceBrand();
    Event::fake([CouponRedeemed::class]);
    $order = couponLifecycleOrder();
    $redemption = couponLifecycleRedemption(['order_id' => $order->getKey()]);

    try {
        DB::transaction(function () use ($order): void {
            app(SpendCouponRedemptions::class)->handle($order);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
        // expected
    }

    Event::assertNotDispatched(CouponRedeemed::class);
    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Reserved);
});

it('keeps a paid-for use when a never-paid reason arrives later (R9)', function (string $reason): void {
    $brand = paidInvoiceBrand();
    Event::fake([CouponRedemptionReleased::class]);
    $order = Order::factory()->create();
    $redemption = couponLifecycleRedemption(['order_id' => $order->getKey(), 'state' => CouponRedemptionState::Spent]);

    event(new OrderCancelled($order->getKey(), $brand->getKey(), 'cart', (string) Str::ulid(), null, $reason, null, now()->toIso8601String()));

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Spent);
    Event::assertNotDispatched(CouponRedemptionReleased::class);
})->with([ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED, WithdrawRegistrationPayable::REASON_REGISTRATION_CANCELLED, AbandonedCheckouts::REASON]);

it('releases once when the same cancellation or whole refund is replayed', function (): void {
    $brand = paidInvoiceBrand();
    $cancelled = Order::factory()->create();
    $refunded = Order::factory()->paid()->create();
    couponLifecycleRedemption(['order_id' => $cancelled->getKey(), 'state' => CouponRedemptionState::Spent]);
    couponLifecycleRedemption(['order_id' => $refunded->getKey(), 'state' => CouponRedemptionState::Spent]);

    for ($i = 0; $i < 2; $i++) {
        event(new OrderCancelled($cancelled->getKey(), $brand->getKey(), 'cart', (string) Str::ulid(), null, CancelOrderForUnpaidReversal::REASON_REVERSAL_UNPAID, null, now()->toIso8601String()));
        event(new OrderRefunded($refunded->getKey(), $brand->getKey(), 'cart', (string) Str::ulid(), '10.00', 'EUR', null, 'customer-request', now()->toIso8601String(), true));
    }

    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    expect(CouponRedemption::query()->where('state', CouponRedemptionState::Released)->count())->toBe(2)
        ->and($rendered)->toContain('konventix_coupon_redemptions_total{brand="'.$brand->slug.'",state="released"} 2');
});

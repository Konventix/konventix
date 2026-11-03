<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\GiveCouponUseBack;
use Konventix\Commerce\Actions\ReleaseCouponRedemptions;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Events\CouponRedemptionReleased;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * #443: a release and a hand-given-back use announce themselves, and count
 * themselves in the metrics, only once the transaction around them commits
 * (`ReleaseCouponRedemptions::dispatchAfterCommit()`). The spend half is in
 * `CouponRedemptionLifecycleTest`.
 *
 * Helper names prefixed `couponRollback*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function couponRollbackRedemption(CouponRedemptionState $state, ?string $orderId): CouponRedemption
{
    $coupon = Coupon::factory()->create(['kind' => CouponKind::AmountPerOrder, 'value' => '5.00', 'combinable' => true, 'starts_at' => now()->subDay()]);
    $code = CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'code' => 'RB'.Str::upper(Str::random(6))]);

    return CouponRedemption::factory()->create([
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'state' => $state,
        'order_id' => $orderId,
        'registration_id' => null,
        'waitlist_entry_id' => null,
        'spent_at' => $state === CouponRedemptionState::Spent ? now() : null,
        'discount_net' => '4.20',
        'discount_gross' => '5.00',
        'currency' => 'EUR',
    ]);
}

function couponRollbackReleasedMetric(string $slug): string
{
    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    return str_contains($rendered, 'konventix_coupon_redemptions_total{brand="'.$slug.'",state="released"}') ? 'counted' : 'absent';
}

it('announces and counts nothing when the transaction around a release rolls back', function (): void {
    $brand = paidInvoiceBrand();
    Event::fake([CouponRedemptionReleased::class]);
    $order = Order::factory()->create();
    $redemption = couponRollbackRedemption(CouponRedemptionState::Reserved, $order->getKey());

    try {
        DB::transaction(function () use ($order): void {
            expect(app(ReleaseCouponRedemptions::class)->handle($order->getKey(), 'payment_window_expired'))->toBe(1);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
        // expected
    }

    Event::assertNotDispatched(CouponRedemptionReleased::class);
    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Reserved)
        ->and(couponRollbackReleasedMetric($brand->slug))->toBe('absent');
});

it('announces and counts a release once the transaction around it commits', function (): void {
    $brand = paidInvoiceBrand();
    $order = Order::factory()->create();
    $redemption = couponRollbackRedemption(CouponRedemptionState::Reserved, $order->getKey());

    DB::transaction(fn () => app(ReleaseCouponRedemptions::class)->handle($order->getKey(), 'payment_window_expired'));

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Released)
        ->and(couponRollbackReleasedMetric($brand->slug))->toBe('counted');
});

it('announces and counts nothing when the transaction around a given-back use rolls back', function (): void {
    $brand = paidInvoiceBrand();
    Event::fake([CouponRedemptionReleased::class]);
    $order = Order::factory()->paid()->create();
    $redemption = couponRollbackRedemption(CouponRedemptionState::Spent, $order->getKey());

    try {
        DB::transaction(function () use ($redemption): void {
            app(GiveCouponUseBack::class)->handle($redemption, 'goodwill');

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
        // expected
    }

    Event::assertNotDispatched(CouponRedemptionReleased::class);
    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Spent)
        ->and(couponRollbackReleasedMetric($brand->slug))->toBe('absent');
});

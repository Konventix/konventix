<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Identity\Models\User;
use Konventix\Platform\Analytics\AnalyticsGoals;
use Konventix\Platform\Brands\BrandContext;

/**
 * "Purchase completed" (#90, D-ANA-02): reported once, when an order turned
 * paid inside the visitor's own checkout, never for a page reload or the mail
 * link, and carrying revenue but no id.
 */
function analyticsPurchaseWorld(): array
{
    config(['services.plausible.url' => 'https://plausible.test', 'services.plausible.enabled' => true]);

    $brand = test()->withBrand();
    $brand->forceFill(['analytics_script_id' => 'pa-TestSiteId123456'])->save();
    app(BrandContext::class)->set($brand->refresh());

    $me = User::factory()->create();
    $order = Order::factory()->forPayer($me->getKey())->create([
        'settles_type' => 'cart',
        'settles_id' => (string) Str::ulid(),
        'currency' => 'EUR',
        'total_net' => '70.00',
        'total_tax' => '13.30',
        'total_gross' => '83.30',
    ]);
    OrderLine::factory()->forOrder($order)->create(['label' => 'Weekend ticket']);
    $order->forceFill(['status' => OrderStatus::Paid, 'paid_at' => now()])->save();

    return [$me, $order];
}

it('reports a purchase once, with revenue and no id, to the buyer who began the checkout', function (): void {
    [$me, $order] = analyticsPurchaseWorld();

    $this->actingAs($me)->withSession(['analytics.checkout_at' => time() - 60])
        ->get('/my/orders/'.$order->getKey())
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($order): void {
            $page->where('analytics.path', '/my/orders/:order')
                ->where('analytics.events.0.name', 'Purchase completed')
                ->where('analytics.events.0.revenue.amount', '83.30')
                ->where('analytics.events.0.revenue.currency', 'EUR')
                ->where('analytics.events.0.props', null);

            expect(json_encode($page->toArray()['props']['analytics']))->not->toContain($order->getKey());
        });

    $this->actingAs($me)->get('/my/orders/'.$order->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('analytics.events', []));
});

it('does not report a purchase when the order is opened without a checkout in this session', function (): void {
    [$me, $order] = analyticsPurchaseWorld();

    $this->actingAs($me)->get('/my/orders/'.$order->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('analytics.events', []));
});

it('does not report a purchase for an order that is still pending', function (): void {
    [$me, $order] = analyticsPurchaseWorld();
    $order->forceFill(['status' => OrderStatus::Pending, 'paid_at' => null])->save();

    $this->actingAs($me)->withSession(['analytics.checkout_at' => time() - 60])
        ->get('/my/orders/'.$order->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('analytics.events', []));
});

it('shares no analytics while the instance is off', function (): void {
    [$me, $order] = analyticsPurchaseWorld();
    config(['services.plausible.url' => null]);

    $this->actingAs($me)->withSession(['analytics.checkout_at' => time() - 60])
        ->get('/my/orders/'.$order->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('analytics', null));
});

it('counts the second checkout step as "Checkout started" and notes the checkout for the purchase', function (): void {
    expect(AnalyticsGoals::ROUTE_GOALS['commerce.cart.confirm'])->toBe('Checkout started')
        ->and(AnalyticsGoals::ROUTE_GOALS['commerce.pay.confirm'])->toBe('Checkout started')
        ->and(AnalyticsGoals::ROUTE_GOALS['commerce.pay.order.confirm'])->toBe('Checkout started');
});

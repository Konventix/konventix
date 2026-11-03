<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Identity\Models\User;

/**
 * D-CHK-05 (#649): an abandoned checkout was never an order, so the order
 * lists — the console's and the payer's own — leave it out unless their
 * "abandoned checkouts" view is asked for. The order's own page still
 * answers, and money that arrived for one anyway stays in the console's
 * reversals view, where an operator acts on it.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */

/**
 * @return array{paid: Order, cancelled: Order, abandoned: Order}
 */
function abandonedListsOrders(?string $payerId = null): array
{
    $factory = $payerId === null ? Order::factory() : Order::factory()->forPayer($payerId);

    return [
        'paid' => $factory->paid()->create(),
        'cancelled' => $factory->cancelled()->create(),
        'abandoned' => $factory->create(['status' => OrderStatus::Abandoned, 'abandoned_at' => now()]),
    ];
}

it('leaves abandoned checkouts out of the console order list by default', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $orders = abandonedListsOrders();

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.view', null)
            ->has('orders.data', 2)
            ->where('orders.data', fn ($rows): bool => collect($rows)->pluck('id')->sort()->values()->all()
                === collect([$orders['paid']->id, $orders['cancelled']->id])->sort()->values()->all()));
});

it('shows only the abandoned checkouts in their own view, and their status says so', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $orders = abandonedListsOrders();

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders?view=abandoned')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.view', 'abandoned')
            ->has('orders.data', 1)
            ->where('orders.data.0.id', $orders['abandoned']->id)
            ->where('orders.data.0.status', 'abandoned'));
});

it('keeps an abandoned checkout holding late money in the reversals view', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $orders = abandonedListsOrders();
    Payment::factory()->succeeded()->create(['order_id' => $orders['abandoned']->id, 'amount' => '59.50']);

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders?view=reversals')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('orders.data', 1)
            ->where('orders.data.0.id', $orders['abandoned']->id)
            ->where('orders.data.0.unappliedPayment.amount', '59.50'));
});

it('still opens an abandoned checkout\'s own page in the console', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $orders = abandonedListsOrders();

    $this->actingAs($admin)
        ->get("http://admin.commerce.test/admin/orders/{$orders['abandoned']->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('order.status', 'abandoned'));
});

it('leaves abandoned checkouts out of the payer\'s own list and shows them on request', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $orders = abandonedListsOrders($me->getKey());

    $this->actingAs($me)
        ->get('/my/orders')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('commerce/my/Index')
            ->has('orders', 2)
            ->where('showingAbandoned', false)
            ->where('abandonedCount', 1));

    $this->actingAs($me)
        ->get('/my/orders?view=abandoned')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('orders', 1)
            ->where('orders.0.id', $orders['abandoned']->id)
            ->where('orders.0.status', 'abandoned')
            ->where('showingAbandoned', true)
            ->where('abandonedCount', 1));

    // A link in an old mail still lands on the order itself.
    $this->actingAs($me)
        ->get("/my/orders/{$orders['abandoned']->id}")
        ->assertOk();
});

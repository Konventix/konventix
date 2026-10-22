<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Actions\MarkLinePrepared;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Fulfillment\PickupCodeImage;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Identity\Models\User;

/**
 * F5c (D-COM-22, D-COM-23, D-COM-24, D-COM-29, ADR-0087 point 5): the
 * payer's own order page shows the pickup code and its QR once a pickup
 * order is paid, the pickup point and the forfeit note, the photo-ID line for
 * 16/18 goods and where each line stands. Nothing before the payment, nothing
 * after a refund, nothing for an order without goods to collect.
 */
it('shows the code, its QR, the pickup point and where each line stands once the order is paid', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    [$order, $line] = pickupCodePaidOrder($brand, $buyer, productAttributes: ['age_restriction' => AgeRestriction::From16]);

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('commerce/my/Show')
            ->where('order.status', 'paid')
            ->where('order.fulfillment.pickupPointName', 'Infopoint')
            ->where('order.pickup.code', $order->pickup_code)
            ->where('order.pickup.qrSvg', app(PickupCodeImage::class)->svg($order->pickup_code))
            ->where('order.pickup.open', true)
            ->where('order.pickup.minimumAge', 16)
            ->has('order.pickup.lines', 1)
            ->where('order.pickup.lines.0.orderLineId', $line->getKey())
            ->where('order.pickup.lines.0.label', 'Club Mate')
            ->where('order.pickup.lines.0.quantity', 6)
            ->where('order.pickup.lines.0.status', 'paid')
            ->where('order.pickup.lines.0.leftQuantity', 6)
            ->where('order.pickup.lines.0.handedOverQuantity', 0)
            ->where('order.pickup.lines.0.minimumAge', 16));
});

it('shows no code before the payment', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $order = pickupCodeOrder($brand, $buyer);

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.status', 'pending')
            ->where('order.fulfillment.type', 'pickup_at_event')
            ->where('order.pickup', null));
});

it('shows the code of a pickup at the organiser too', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    [$order] = pickupCodePaidOrder($brand, $buyer, type: FulfillmentType::Pickup);

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.fulfillment.type', 'pickup')
            ->where('order.pickup.code', $order->pickup_code)
            ->where('order.pickup.minimumAge', null));
});

it('shows no code on an order with nothing to collect', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    [$order] = pickupCodePaidOrder($brand, $buyer, type: FulfillmentType::None);

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.status', 'paid')
            ->where('order.fulfillment', null)
            ->where('order.pickup', null));
});

it('keeps the code and the standing while goods are handed over, and closes the card when all is collected', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    [$order, $line] = pickupCodePaidOrder($brand, $buyer, quantity: 6, productAttributes: ['age_restriction' => AgeRestriction::From18]);

    app(MarkLinePrepared::class)->handle($line);
    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.pickup.lines.0.status', 'prepared')
            ->where('order.pickup.lines.0.leftQuantity', 6));

    app(HandOverLines::class)->handle($order, [$line->getKey() => 2], ageConfirmed: true);
    $this->app->forgetScopedInstances();
    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.pickup.code', $order->pickup_code)
            ->where('order.pickup.open', true)
            ->where('order.pickup.minimumAge', 18)
            ->where('order.pickup.lines.0.status', 'prepared')
            ->where('order.pickup.lines.0.handedOverQuantity', 2)
            ->where('order.pickup.lines.0.leftQuantity', 4));

    app(HandOverLines::class)->handle($order->fresh(), [$line->getKey() => 4], ageConfirmed: true);
    $this->app->forgetScopedInstances();
    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.pickup.open', false)
            ->where('order.pickup.minimumAge', null)
            ->where('order.pickup.lines.0.status', 'handed_over')
            ->where('order.pickup.lines.0.leftQuantity', 0));
});

it('counts units a refund took back as not left to collect', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    [$order, $line] = pickupCodePaidOrder($brand, $buyer, quantity: 6);
    CreditNoteLine::factory()->create(['order_line_id' => $line->getKey(), 'quantity' => 2]);

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.pickup.lines.0.creditedQuantity', 2)
            ->where('order.pickup.lines.0.leftQuantity', 4));
});

it('shows no code once the order is refunded', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    [$order] = pickupCodePaidOrder($brand, $buyer);
    $order->forceFill(['status' => OrderStatus::Refunded])->save();

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.status', 'refunded')
            ->where('order.pickup', null));
});

it('shows the code to nobody but the payer', function (): void {
    $brand = fulfillmentBrand();
    [$order] = pickupCodePaidOrder($brand, User::factory()->create());

    $this->actingAs(User::factory()->create())->get("/my/orders/{$order->getKey()}")->assertNotFound();
    auth()->logout();
    $this->get("/my/orders/{$order->getKey()}")->assertRedirect();
});

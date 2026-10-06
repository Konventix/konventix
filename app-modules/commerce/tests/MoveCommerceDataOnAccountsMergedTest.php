<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8): orders and carts move with the payer; issued invoices
 * are immutable snapshots (ADR-0031) and only follow through the order.
 * Two open carts on one brand cannot both be open for one payer
 * (`carts_one_open_per_payer`): the closed account's is abandoned — left
 * on the closed account, due now, for `commerce:expire-carts` to release.
 */
it('moves orders and carts and leaves the invoice snapshot alone', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $order = Order::factory()->forPayer($closed)->paid()->create();
    $invoice = Invoice::factory()->forOrder($order)->create();
    $snapshot = $invoice->refresh()->getAttributes();
    $cart = Cart::factory()->forPayer($closed)->create();

    $report = identityMergeDispatch($survivor, $closed);

    expect($order->refresh()->payer_user_id)->toBe($survivor)
        ->and($cart->refresh()->payer_user_id)->toBe($survivor)
        ->and($invoice->refresh()->getAttributes())->toBe($snapshot)
        ->and(identityMergeLines($report, 'commerce'))->toBe([
            ['module' => 'commerce', 'what' => 'Orders', 'count' => 1],
            ['module' => 'commerce', 'what' => 'Carts', 'count' => 1],
        ]);
});

it('abandons the closed account open cart when the survivor has one on the same brand', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $kept = Cart::factory()->forPayer($survivor)->create();
    $abandoned = Cart::factory()->forPayer($closed)->create(['expires_at' => now()->addMinutes(15)]);
    $expired = Cart::factory()->forPayer($closed)->expired()->create();

    $this->withBrand(Brand::factory()->create());
    $otherBrandCart = Cart::factory()->forPayer($closed)->create();
    $this->withBrand($brand);

    $report = identityMergeDispatch($survivor, $closed);

    $abandoned->refresh();
    expect($kept->refresh()->status)->toBe(CartStatus::Open)
        ->and($abandoned->payer_user_id)->toBe($closed)
        ->and($abandoned->status)->toBe(CartStatus::Open)
        ->and($abandoned->expires_at->lessThanOrEqualTo(now()))->toBeTrue()
        ->and($expired->refresh()->payer_user_id)->toBe($survivor)
        ->and(Cart::withoutBrandScope()->find($otherBrandCart->getKey())->payer_user_id)->toBe($survivor)
        ->and(identityMergeLines($report, 'commerce', 'conflicts'))->toBe([[
            'module' => 'commerce',
            'what' => 'Open cart on the same brand',
            'resolution' => "The surviving account keeps its cart; the closed account's cart is released at the next cart sweep.",
        ]]);
});

it('changes nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    Cart::factory()->forPayer($survivor)->create();
    $abandoned = Cart::factory()->forPayer($closed)->create();
    Order::factory()->forPayer($closed)->create();

    identityMergeDispatch($survivor, $closed);
    $due = $abandoned->refresh()->expires_at;
    $again = identityMergeDispatch($survivor, $closed);

    expect($again->toArray())->toBe(['moved' => [], 'conflicts' => []])
        ->and($abandoned->refresh()->expires_at->equalTo($due))->toBeTrue();
});

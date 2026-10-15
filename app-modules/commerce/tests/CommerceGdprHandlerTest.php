<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\ReversalStatus;
use Konventix\Commerce\Events\CartLineRemoved;
use Konventix\Commerce\Gdpr\CommerceGdprHandler;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * Commerce's contribution to a subject request (ADR-0044): export by the
 * payer column, erase nothing — an issued invoice is retained under §147 AO.
 */
it('is registered with Compliance under its module name', function (): void {
    expect(app(GdprHandlerRegistry::class)->has('commerce'))->toBeTrue()
        ->and(app(GdprHandlerRegistry::class)->get('commerce'))->toBeInstanceOf(CommerceGdprHandler::class);
});

it('exports the subject\'s orders and invoices across every brand of the operator', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();

    $mine = Order::factory()->forPayer($user->getKey())->paid()->create();
    Invoice::factory()->create(['order_id' => $mine->getKey(), 'invoice_number' => 'KVX-2026-00007']);
    Order::factory()->forPayer(User::factory()->create()->getKey())->create();

    // A second brand under the same operator, ADR-0050: the request spans
    // the operator, so this order must appear in the same archive rather
    // than being invisible to a handler that used to be handed one brand.
    $elsewhere = Brand::factory()->create();
    $this->withBrand($elsewhere);
    $alsoMine = Order::factory()->forPayer($user->getKey())->create();
    OrderLine::factory()->forOrder($alsoMine)->create();
    // The export job runs scoped to the brand the request was filed on
    // (#477): the other brand's lines must still come along.
    $this->withBrand($brand);

    $export = (new CommerceGdprHandler)->exportFor(SubjectRef::forUser($user->getKey()));

    expect($export['orders'])->toHaveCount(2)
        ->and(collect($export['orders'])->pluck('id')->all())->toEqualCanonicalizing([$mine->getKey(), $alsoMine->getKey()]);

    $mineExport = collect($export['orders'])->firstWhere('id', $mine->getKey());

    expect($mineExport['invoices'][0]['invoice_number'])->toBe('KVX-2026-00007')
        ->and($mineExport['invoices'][0]['billing_party'])->toBeArray()
        ->and(collect($export['orders'])->firstWhere('id', $alsoMine->getKey())['lines'])->toHaveCount(1);
});

it('erases nothing in either deletion mode and keeps the payer link', function (DeletionMode $mode): void {
    $this->withBrand();
    $user = User::factory()->create();
    $order = Order::factory()->forPayer($user->getKey())->paid()->create();
    Invoice::factory()->create(['order_id' => $order->getKey()]);

    (new CommerceGdprHandler)->delete(SubjectRef::forUser($user->getKey()), $mode);

    expect(Order::query()->count())->toBe(1)
        ->and(Invoice::query()->count())->toBe(1)
        ->and($order->refresh()->payer_user_id)->toBe($user->getKey());
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);

it('exports the subject\'s carts across every brand of the operator (ADR-0047, ADR-0050)', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();

    $variant = ProductVariant::factory()->for(Product::factory(), 'product')->withCapacity(10)->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 2);

    // Another payer's cart must not appear, but this payer's cart on a
    // different brand of the same operator now does — the request spans
    // the operator (ADR-0050).
    app(OpenCart::class)->handle($brand->getKey(), (string) Str::ulid());
    $elsewhere = Brand::factory()->create();
    $this->withBrand($elsewhere);
    $alsoMine = app(OpenCart::class)->handle($elsewhere->getKey(), $user->getKey());
    CartLine::factory()->forCart($alsoMine)->create();
    $this->withBrand($brand);

    $export = (new CommerceGdprHandler)->exportFor(SubjectRef::forUser($user->getKey()));

    expect($export['carts'])->toHaveCount(2)
        ->and(collect($export['carts'])->pluck('id')->all())->toEqualCanonicalizing([$cart->id, $alsoMine->id]);

    $mineExport = collect($export['carts'])->firstWhere('id', $cart->id);

    expect($mineExport['status'])->toBe('open')
        ->and($mineExport['lines'])->toHaveCount(1)
        ->and($mineExport['lines'][0]['kind'])->toBe('product')
        ->and(collect($export['carts'])->firstWhere('id', $alsoMine->id)['lines'])->toHaveCount(1);
});

it('deletes an open cart on erasure, releasing a product line\'s stock', function (DeletionMode $mode): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();

    $variant = ProductVariant::factory()->for(Product::factory(), 'product')->withCapacity(10)->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 3);
    expect($variant->fresh()->stock_consumed)->toBe(3);

    (new CommerceGdprHandler)->delete(SubjectRef::forUser($user->getKey()), $mode);

    expect(Cart::query()->whereKey($cart->getKey())->exists())->toBeFalse()
        ->and($variant->fresh()->stock_consumed)->toBe(0);
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);

it('emits CartLineRemoved for a registration line on erasure, so Registration lets go of it', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();

    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    $requestKey = (string) Str::ulid();
    CartLine::factory()->forCart($cart)->registration($requestKey)->create();

    Event::fake([CartLineRemoved::class]);

    (new CommerceGdprHandler)->delete(SubjectRef::forUser($user->getKey()), DeletionMode::Erase);

    Event::assertDispatched(CartLineRemoved::class, fn (CartLineRemoved $event): bool => $event->cartId === $cart->getKey()
        && $event->requestKey === $requestKey);
});

it('leaves a checked-out or expired cart alone on erasure', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $checkedOut = Cart::factory()->forPayer($user->getKey())->create([
        'status' => CartStatus::CheckedOut,
        'checked_out_order_id' => (string) Str::ulid(),
    ]);
    $expired = Cart::factory()->forPayer($user->getKey())->expired()->create();

    (new CommerceGdprHandler)->delete(SubjectRef::forUser($user->getKey()), DeletionMode::Erase);

    expect(Cart::query()->whereKey($checkedOut->getKey())->exists())->toBeTrue()
        ->and(Cart::query()->whereKey($expired->getKey())->exists())->toBeTrue();
});

it('exports a payment reversal under the payment it reversed', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $order = Order::factory()->forPayer($user->getKey())->paid()->create();
    $succeeded = Payment::factory()->succeeded()->create(['order_id' => $order->getKey(), 'amount' => '119.00']);
    Payment::factory()->failed()->create(['order_id' => $order->getKey()]);

    PaymentReversal::factory()->create([
        'payment_id' => $succeeded->getKey(),
        'order_id' => $order->getKey(),
        'provider_reference' => 'dp_gdpr189',
        'reason_code' => 'fraudulent',
        'occurred_at' => '2026-09-20 10:00:00',
        'finalized_at' => '2026-09-21 09:00:00',
        'repay_due_on' => '2026-09-27',
    ]);

    $export = (new CommerceGdprHandler)->exportFor(SubjectRef::forUser($user->getKey()));
    $payments = collect($export['orders'][0]['payments']);
    $reversed = $payments->firstWhere('status', PaymentStatus::Succeeded->value);
    $failed = $payments->firstWhere('status', PaymentStatus::Failed->value);

    // The factory's defaults are kind `return`, status `final`, 119.00 EUR;
    // the timestamps are stored in UTC, so ISO 8601 carries +00:00.
    expect($reversed['reversals'])->toBe([[
        'kind' => 'return',
        'status' => 'final',
        'amount' => '119.00',
        'currency' => 'EUR',
        'provider_reference' => 'dp_gdpr189',
        'reason_code' => 'fraudulent',
        'occurred_at' => '2026-09-20T10:00:00+00:00',
        'finalized_at' => '2026-09-21T09:00:00+00:00',
        'repay_due_on' => '2026-09-27',
    ]])
        // Grouped by payment_id: the failed attempt on the same order reversed nothing.
        ->and($failed['reversals'])->toBe([])
        ->and($reversed['reversals'][0])->not->toHaveKey('fee_amount');
});

it('exports an open dispute and a withdrawn reversal as well, oldest first', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $order = Order::factory()->forPayer($user->getKey())->paid()->create();
    $payment = Payment::factory()->succeeded()->create(['order_id' => $order->getKey()]);

    PaymentReversal::factory()->open()->create([
        'payment_id' => $payment->getKey(),
        'order_id' => $order->getKey(),
        'occurred_at' => '2026-09-22 08:00:00',
    ]);
    PaymentReversal::factory()->create([
        'payment_id' => $payment->getKey(),
        'order_id' => $order->getKey(),
        'status' => ReversalStatus::Withdrawn,
        'occurred_at' => '2026-09-19 08:00:00',
    ]);

    $export = (new CommerceGdprHandler)->exportFor(SubjectRef::forUser($user->getKey()));
    $reversals = $export['orders'][0]['payments'][0]['reversals'];

    // 2026-09-19 (withdrawn) precedes 2026-09-22 (open); no status filter.
    expect(array_column($reversals, 'status'))->toBe(['withdrawn', 'open'])
        ->and($reversals[1]['finalized_at'])->toBeNull()
        ->and($reversals[1]['repay_due_on'])->toBeNull();
});

it('exports no reversal of another payer', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $mine = Order::factory()->forPayer($user->getKey())->paid()->create();
    $myPayment = Payment::factory()->succeeded()->create(['order_id' => $mine->getKey()]);
    PaymentReversal::factory()->create([
        'payment_id' => $myPayment->getKey(),
        'order_id' => $mine->getKey(),
        'provider_reference' => 'dp_mine',
    ]);

    $theirs = Order::factory()->forPayer(User::factory()->create()->getKey())->paid()->create();
    $theirPayment = Payment::factory()->succeeded()->create(['order_id' => $theirs->getKey()]);
    PaymentReversal::factory()->create([
        'payment_id' => $theirPayment->getKey(),
        'order_id' => $theirs->getKey(),
        'provider_reference' => 'dp_not_mine',
    ]);

    $export = (new CommerceGdprHandler)->exportFor(SubjectRef::forUser($user->getKey()));

    $references = collect($export['orders'])
        ->flatMap(fn (array $order): array => $order['payments'])
        ->flatMap(fn (array $payment): array => $payment['reversals'])
        ->pluck('provider_reference');

    // Only the subject's own reversal: the query is bounded by the subject's order ids.
    expect($references->all())->toBe(['dp_mine']);
});

it('keeps payment reversals on erasure', function (DeletionMode $mode): void {
    $this->withBrand();
    $user = User::factory()->create();
    $order = Order::factory()->forPayer($user->getKey())->paid()->create();
    $payment = Payment::factory()->succeeded()->create(['order_id' => $order->getKey()]);
    PaymentReversal::factory()->create(['payment_id' => $payment->getKey(), 'order_id' => $order->getKey()]);

    (new CommerceGdprHandler)->delete(SubjectRef::forUser($user->getKey()), $mode);

    // A reversal is retained like the invoice it corrects (ADR-0057).
    expect(PaymentReversal::withoutBrandScope()->count())->toBe(1);
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);

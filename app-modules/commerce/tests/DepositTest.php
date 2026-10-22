<?php

declare(strict_types=1);

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use horstoeko\zugferd\ZugferdXsdValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ChangeCartLineQuantity;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Actions\RemoveCartLine;
use Konventix\Commerce\Data\CreditNoteLineSelectionData;
use Konventix\Commerce\Documents\InvoiceDocumentRenderer;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Exceptions\CreditNoteExceedsInvoiceException;
use Konventix\Commerce\Jobs\GenerateInvoiceDocument;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Tax\GermanVat;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * F5a (D-COM-26): the deposit (Pfand) — an optional amount per unit on a
 * product or a variant, charged as its own line at the goods' tax class in
 * the cart, the order and the invoice, and refunded with the goods. Entered
 * gross since D-COM-34 (#597): the line costs exactly quantity × the deposit
 * and its net and VAT are taken out of that.
 *
 * The arithmetic of the running example: a reduced-rate (7 %) product at
 * 10.00 net with a deposit of 0.50 gross per unit, two units. Goods
 * 20.00 + 1.40 = 21.40 gross; deposit 1.00 gross = 0.93 net + 0.07 tax
 * (1.00 ÷ 1.07 = 0.9346); the order 20.93 net, 1.47 tax, 22.40 gross.
 *
 * Helper names are prefixed `deposit*` (Pest helpers are process-global,
 * .ai/rules/tests.md); `cartCheckoutAccount()` and friends live in this
 * module's Helpers.php.
 */
final class DepositRefundSpyAdapter implements SettlementAdapter
{
    /** @var list<string> */
    public array $refunds = [];

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        $this->refunds[] = $amount;

        return 're_deposit_spy_'.count($this->refunds);
    }
}

function depositBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

/**
 * @param  array<string, mixed>  $product
 * @param  array<string, mixed>  $variant
 */
function depositVariant(array $product = [], array $variant = []): ProductVariant
{
    $model = Product::factory()->published()->create(array_merge([
        'name' => 'Club Mate',
        'tax_class' => TaxClass::Reduced,
        'unit_amount_net' => '10.00',
        'deposit_gross' => '0.50',
    ], $product));

    return ProductVariant::factory()->for($model, 'product')->withCapacity(50)->create(array_merge(['label' => '0,5 l'], $variant));
}

/**
 * A paid cart order for the running example, through the real path: cart,
 * checkout, the provider's success (which issues the Rechnung).
 *
 * @return array{0: Order, 1: OrderLine, 2: OrderLine, 3: Invoice, 4: User}
 */
function depositPaidOrder(int $quantity = 2, ?ProductVariant $variant = null): array
{
    $brand = depositBrand();
    Storage::fake('invoices');
    Mail::fake();
    $user = User::factory()->create();
    $variant ??= depositVariant();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, $quantity);
    $account = cartCheckoutAccount();

    $redirect = app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));
    $order = Order::query()->where('settles_type', 'cart')->sole();
    app(RecordPaymentSuccess::class)->handle(Payment::withoutBrandScope()->whereKey($redirect->paymentId)->sole());

    $goods = OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', 'product')->sole();
    $deposit = OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', OrderLine::KIND_DEPOSIT)->sole();

    return [$order->fresh(), $goods, $deposit, Invoice::query()->where('order_id', $order->getKey())->sole(), $user];
}

it('uses the variant\'s own deposit over the product\'s, and treats zero as none', function (): void {
    depositBrand();

    $inherits = depositVariant(['deposit_gross' => '0.50']);
    $overrides = depositVariant(['deposit_gross' => '0.50'], ['deposit_gross' => '0.10']);
    $none = depositVariant(['deposit_gross' => '0.50'], ['deposit_gross' => '0.00']);
    $plain = depositVariant(['deposit_gross' => null]);
    $zeroProduct = depositVariant(['deposit_gross' => '0.00']);

    expect($inherits->load('product')->effectiveDepositGross())->toBe('0.50')
        ->and($overrides->load('product')->effectiveDepositGross())->toBe('0.10')
        ->and($none->load('product')->effectiveDepositGross())->toBeNull()
        ->and($plain->load('product')->effectiveDepositGross())->toBeNull()
        ->and($zeroProduct->load('product')->effectiveDepositGross())->toBeNull();
});

it('snapshots the deposit on the cart line and keeps it on a second add', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $variant = depositVariant();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    $line = app(AddProductToCart::class)->handle($cart, $variant, 1);
    expect($line->deposit_gross)->toBe('0.50');

    // The operator changes the deposit afterwards: the line keeps what it was
    // created with, the way it keeps its price.
    $variant->product->forceFill(['deposit_gross' => '0.80'])->save();
    $merged = app(AddProductToCart::class)->handle($cart, $variant->fresh(), 2);

    expect($merged->getKey())->toBe($line->getKey())
        ->and($merged->quantity)->toBe(3)
        ->and($merged->fresh()->deposit_gross)->toBe('0.50');

    $other = depositVariant(['deposit_gross' => null]);
    expect(app(AddProductToCart::class)->handle($cart, $other, 1)->deposit_gross)->toBeNull();
});

it('shows the deposit as its own row under the goods on the cart page and adds it to the total', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $variant = depositVariant();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    $line = app(AddProductToCart::class)->handle($cart, $variant, 2);

    $this->actingAs($user)->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Show')
            ->has('cart.lines', 2)
            ->where('cart.lines.0.kind', 'product')
            ->where('cart.lines.0.lineGross', '21.40')
            ->where('cart.lines.1.kind', 'deposit')
            ->where('cart.lines.1.id', $line->getKey().':deposit')
            ->where('cart.lines.1.label', 'Deposit — Club Mate — 0,5 l')
            ->where('cart.lines.1.quantity', 2)
            ->where('cart.lines.1.canChangeQuantity', false)
            ->where('cart.lines.1.lineGross', '1.00')
            ->where('cart.lines.1.unitAmountGross', '0.50')
            // 0.50 ÷ 1.07 = 0.4673
            ->where('cart.lines.1.unitAmountNet', '0.47')
            ->where('cart.subtotalGross', '22.40')
            ->where('cart.totalNet', '20.93')
            ->where('cart.totalTax', '1.47')
            ->where('cart.totalGross', '22.40'));
});

it('lets the deposit follow the goods when the quantity changes or the line is removed', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $variant = depositVariant();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    $line = app(AddProductToCart::class)->handle($cart, $variant, 2);

    app(ChangeCartLineQuantity::class)->handle($line->fresh(), 4);

    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.lines.1.quantity', 4)
            ->where('cart.lines.1.lineGross', '2.00'));

    app(RemoveCartLine::class)->handle($line->fresh());

    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.lines', [])
            ->where('cart.totalGross', '0.00'));
});

it('shows no deposit row for a product without one', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, depositVariant(['deposit_gross' => null]), 1);

    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('cart.lines', 1));
});

it('never discounts the deposit, and it does not count towards a coupon\'s minimum order', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, depositVariant(), 2);

    $half = Coupon::factory()->kind(CouponKind::Percent, '50.00')->create(['name' => 'Half']);
    CouponCode::factory()->forCoupon($half)->create(['code' => 'HALF']);

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'HALF'])->assertSessionHasNoErrors();

    // Goods 21.40 → 10.70 gross (10.00 net + 0.70 tax); deposit stays 1.00.
    // Subtotal 22.40 − 10.70 = 11.70.
    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.subtotalGross', '22.40')
            ->where('cart.lines.1.lineGross', '1.00')
            ->where('cart.coupons.0.discountGross', '10.70')
            ->where('cart.totalGross', '11.70'));

    // The goods alone cost 21.40; with the deposit they would pass 22.00.
    $strict = Coupon::factory()->kind(CouponKind::Percent, '10.00')->create(['name' => 'Big spender', 'min_order_gross' => '22.00']);
    CouponCode::factory()->forCoupon($strict)->create(['code' => 'BIGSPEND']);

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'BIGSPEND'])->assertSessionHasErrors('code');
});

it('writes the deposit as its own order line right after the goods, at the goods\' tax class', function (): void {
    [$order, $goods, $deposit] = depositPaidOrder();

    $lines = OrderLine::query()->where('order_id', $order->getKey())->orderBy('position')->get();

    expect($lines)->toHaveCount(2)
        ->and($lines[0]->getKey())->toBe($goods->getKey())
        ->and($lines[1]->getKey())->toBe($deposit->getKey())
        ->and($goods->position)->toBe(1)
        ->and($deposit->position)->toBe(2)
        ->and($deposit->label)->toBe('Deposit — Club Mate — 0,5 l')
        ->and($deposit->settles_ref)->toBe($goods->settles_ref)
        ->and($deposit->quantity)->toBe(2)
        ->and($deposit->unit_amount_net)->toBe('0.47')
        ->and($deposit->tax_class)->toBe(TaxClass::Reduced)
        ->and($deposit->tax_rate)->toBe('7.00')
        ->and($deposit->line_net)->toBe('0.93')
        ->and($deposit->line_tax)->toBe('0.07')
        ->and($deposit->line_gross)->toBe('1.00')
        ->and($deposit->discount_net)->toBe('0.00');

    expect($order->total_net)->toBe('20.93')
        ->and($order->total_tax)->toBe('1.47')
        ->and($order->total_gross)->toBe('22.40')
        ->and($order->status)->toBe(OrderStatus::Paid);
});

it('lists the deposit line on the confirmation step before the order is placed', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, depositVariant(), 2);
    $account = cartCheckoutAccount();

    $this->actingAs($user)->post('/cart/choose', ['account' => $account->id])->assertRedirect('/cart/confirm');

    $this->actingAs($user)->get('/cart/confirm')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Confirm')
            ->has('summary.lines', 2)
            ->where('summary.lines.0.lineGross', '21.40')
            ->where('summary.lines.1.label', 'Deposit — Club Mate — 0,5 l')
            ->where('summary.lines.1.quantity', 2)
            ->where('summary.lines.1.lineGross', '1.00')
            ->where('summary.totalGross', '22.40'));
});

it('places a discounted order with the deposit undiscounted and the coupon use on the goods line only', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, depositVariant(), 2);
    $half = Coupon::factory()->kind(CouponKind::Percent, '50.00')->create(['name' => 'Half']);
    CouponCode::factory()->forCoupon($half)->create(['code' => 'HALF']);
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'HALF'])->assertSessionHasNoErrors();
    $account = cartCheckoutAccount();

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->sole();
    $lines = OrderLine::query()->where('order_id', $order->getKey())->orderBy('position')->get();

    expect($lines[0]->discount_net)->toBe('10.00')
        ->and($lines[0]->line_net)->toBe('10.00')
        ->and($lines[1]->settles_kind)->toBe(OrderLine::KIND_DEPOSIT)
        ->and($lines[1]->discount_net)->toBe('0.00')
        ->and($lines[1]->line_gross)->toBe('1.00')
        ->and($order->total_net)->toBe('10.93')
        ->and($order->total_gross)->toBe('11.70');
});

it('keeps the order total the exact sum of its lines, at mixed rates', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    // 19 % goods with a deposit, 7 % goods with a deposit, goods without.
    app(AddProductToCart::class)->handle($cart, depositVariant(['tax_class' => TaxClass::Standard, 'unit_amount_net' => '1.19', 'deposit_gross' => '0.08']), 3);
    app(AddProductToCart::class)->handle($cart, depositVariant(['unit_amount_net' => '2.34', 'deposit_gross' => '0.15']), 5);
    app(AddProductToCart::class)->handle($cart, depositVariant(['deposit_gross' => null]), 1);
    $account = cartCheckoutAccount();

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->sole();
    $lines = OrderLine::query()->where('order_id', $order->getKey())->get();

    expect($lines)->toHaveCount(5);

    $sum = static fn (string $column): string => array_reduce(
        $lines->all(),
        static fn (string $carry, OrderLine $line): string => bcadd($carry, (string) $line->{$column}, 2),
        '0.00',
    );

    expect($sum('line_net'))->toBe($order->total_net)
        ->and($sum('line_tax'))->toBe($order->total_tax)
        ->and($sum('line_gross'))->toBe($order->total_gross);
});

it('does not tell Registration about a deposit line, only Commerce\'s own product line', function (): void {
    Event::fake([OrderLineSettled::class]);

    depositPaidOrder();

    // Both lines are announced by kind; a listener that only cares about
    // `registration` ignores them, as Registration's three do.
    Event::assertDispatched(OrderLineSettled::class, fn (OrderLineSettled $e): bool => $e->kind === 'product');
    Event::assertDispatched(OrderLineSettled::class, fn (OrderLineSettled $e): bool => $e->kind === OrderLine::KIND_DEPOSIT);
    Event::assertNotDispatched(OrderLineSettled::class, fn (OrderLineSettled $e): bool => $e->kind === 'registration');
});

it('treats an order of goods and deposits as goods only, so it is not offered for payment at the door', function (): void {
    [$order] = depositPaidOrder();
    SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_ON_SITE]);

    $offered = app(OfferedSettlementAccounts::class)->forOrder($order);

    expect($offered->pluck('provider')->all())->not->toContain(SettlementAccount::PROVIDER_ON_SITE);
});

it('prints the deposit on the Rechnung as a position of its own, with a valid summation', function (): void {
    [$order, , , $invoice] = depositPaidOrder();
    $brandId = (string) $invoice->brand_id;

    expect($invoice->total_net)->toBe('20.93')
        ->and($invoice->total_tax)->toBe('1.47')
        ->and($invoice->total_gross)->toBe('22.40')
        ->and($invoice->isPaid())->toBeTrue();

    (new GenerateInvoiceDocument($invoice->getKey(), $brandId))
        ->handle(app(InvoiceDocumentRenderer::class), app(ActionDispatcher::class));

    $bytes = Storage::disk('invoices')->get($invoice->refresh()->document_path);
    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($bytes);

    $names = [];
    $totals = [];
    $reader->firstDocumentPosition();

    do {
        $reader->getDocumentPositionProductDetails($name, $description, $sellerId, $buyerId, $globalIdType, $globalId);
        $reader->getDocumentPositionLineSummation($lineTotal, $allowances);
        $names[] = $name;
        $totals[] = round($lineTotal, 2);
    } while ($reader->nextDocumentPosition());

    expect($names)->toBe(['Club Mate — 0,5 l', 'Deposit — Club Mate — 0,5 l'])
        ->and($totals)->toBe([20.0, 0.93]);

    // One tax group, at the goods' 7 %, over goods and deposit together.
    $reader->firstDocumentTax();
    $groups = [];

    do {
        $reader->getDocumentTax($category, $type, $basis, $calculated, $rate, $exemptionReason, $exemptionCode, $lineBasis, $allowanceBasis, $taxPoint, $dueCode);
        $groups[number_format($rate, 2, '.', '')] = ['basis' => round($basis, 2), 'tax' => round($calculated, 2)];
    } while ($reader->nextDocumentTax());

    expect($groups)->toBe(['7.00' => ['basis' => 20.93, 'tax' => 1.47]]);

    $reader->getDocumentSummation($grandTotal, $duePayable, $lineTotalAmount, $charge, $allowance, $taxBasis, $tax, $rounding, $prepaid);

    expect($grandTotal)->toEqualWithDelta(22.40, 0.001)
        ->and($lineTotalAmount)->toEqualWithDelta(20.93, 0.001)
        ->and($tax)->toEqualWithDelta(1.47, 0.001)
        ->and($prepaid)->toEqualWithDelta(22.40, 0.001)
        ->and($duePayable)->toEqualWithDelta(0.0, 0.001);

    // The numbering stays gapless: the deposit did not draw a number of its own.
    expect(Invoice::query()->count())->toBe(1);
});

it('refunds the deposit line with the goods line on a partial refund, in one credit note', function (): void {
    [$order, $goods, $deposit] = depositPaidOrder(quantity: 4);

    app(SettlementAdapterRegistry::class)->register('stripe', DepositRefundSpyAdapter::class);
    $spy = app(DepositRefundSpyAdapter::class);
    app()->instance(DepositRefundSpyAdapter::class, $spy);

    // Two of four units of the goods: 20.00 net + 1.40 tax, and two of the four
    // deposits — exactly 2 × 0.50 = 1.00 gross; the VAT share is half of the
    // line's 0.13 (2.00 = 1.87 + 0.13), 0.065 → 0.07, the net the rest.
    app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'customer-request',
        creditLines: [new CreditNoteLineSelectionData($goods->getKey(), 2)],
    );

    $note = CreditNote::query()->where('order_id', $order->getKey())->sole();
    $rows = CreditNoteLine::query()->where('credit_note_id', $note->getKey())->get()->keyBy('order_line_id');

    expect($rows)->toHaveCount(2)
        ->and($rows[$goods->getKey()]->quantity)->toBe(2)
        ->and($rows[$deposit->getKey()]->quantity)->toBe(2)
        ->and($rows[$deposit->getKey()]->tax_rate)->toBe('7.00')
        ->and($rows[$deposit->getKey()]->line_gross)->toBe('1.00')
        ->and($rows[$deposit->getKey()]->line_net)->toBe('0.93')
        ->and($rows[$deposit->getKey()]->line_tax)->toBe('0.07')
        ->and($note->total_gross)->toBe('22.40')
        ->and($spy->refunds)->toBe(['22.40']);

    // The sale stands for the two units kept.
    expect($order->fresh()->status)->toBe(OrderStatus::Paid);

    // A second partial for the rest takes the rest of both lines, to the cent.
    app(RefundOrder::class)->handle(
        $order->fresh(),
        reasonCode: 'customer-request',
        creditLines: [new CreditNoteLineSelectionData($goods->getKey(), 2)],
    );

    $credited = CreditNoteLine::query()->where('order_line_id', $deposit->getKey())->get();

    expect($credited->sum('quantity'))->toBe(4)
        ->and(array_reduce($credited->all(), fn (string $carry, CreditNoteLine $row): string => bcadd($carry, (string) $row->line_gross, 2), '0.00'))->toBe((string) $deposit->line_gross);
});

it('credits the deposit once when the operator also picked it, and caps it at what is left', function (): void {
    [$order, $goods, $deposit] = depositPaidOrder(quantity: 3);

    app(SettlementAdapterRegistry::class)->register('stripe', DepositRefundSpyAdapter::class);
    app()->instance(DepositRefundSpyAdapter::class, app(DepositRefundSpyAdapter::class));

    // The deposit of one unit is given back on its own first.
    app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'goodwill',
        creditLines: [new CreditNoteLineSelectionData($deposit->getKey(), 1)],
    );

    // Goods and deposit both picked for two units: the deposit is not doubled
    // (2, not 2 + 2), and it still fits within what the line has left (2 of 3).
    app(RefundOrder::class)->handle(
        $order->fresh(),
        reasonCode: 'customer-request',
        creditLines: [
            new CreditNoteLineSelectionData($goods->getKey(), 2),
            new CreditNoteLineSelectionData($deposit->getKey(), 2),
        ],
    );

    expect(CreditNoteLine::query()->where('order_line_id', $deposit->getKey())->sum('quantity'))->toBe(3);

    // Everything the deposit line sold has been credited: a third unit of the
    // goods takes no deposit with it, and is still refused only for the goods.
    app(RefundOrder::class)->handle(
        $order->fresh(),
        reasonCode: 'customer-request',
        creditLines: [new CreditNoteLineSelectionData($goods->getKey(), 1)],
    );

    expect(CreditNoteLine::query()->where('order_line_id', $deposit->getKey())->sum('quantity'))->toBe(3)
        ->and(CreditNoteLine::query()->where('order_line_id', $goods->getKey())->sum('quantity'))->toBe(3);
});

it('refuses a credit of more goods than were sold, deposit or not', function (): void {
    [$order, $goods] = depositPaidOrder(quantity: 2);

    app(SettlementAdapterRegistry::class)->register('stripe', DepositRefundSpyAdapter::class);
    app()->instance(DepositRefundSpyAdapter::class, app(DepositRefundSpyAdapter::class));

    expect(fn () => app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'customer-request',
        creditLines: [new CreditNoteLineSelectionData($goods->getKey(), 3)],
    ))->toThrow(CreditNoteExceedsInvoiceException::class);

    expect(CreditNote::query()->count())->toBe(0);
});

it('refunds goods and deposit together on a whole refund and announces no line for a deposit', function (): void {
    [$order] = depositPaidOrder();

    app(SettlementAdapterRegistry::class)->register('stripe', DepositRefundSpyAdapter::class);
    $spy = app(DepositRefundSpyAdapter::class);
    app()->instance(DepositRefundSpyAdapter::class, $spy);

    Event::fake([OrderLineCancelled::class]);

    app(RefundOrder::class)->handle($order, reasonCode: 'customer-request');

    $note = CreditNote::query()->where('order_id', $order->getKey())->sole();

    expect($note->total_gross)->toBe('22.40')
        ->and($spy->refunds)->toBe(['22.40'])
        ->and($order->fresh()->status)->toBe(OrderStatus::Refunded);

    // Only a registration line is Registration's business.
    Event::assertNotDispatched(OrderLineCancelled::class);
});

it('offers the credit dialog the deposit pairing', function (): void {
    [$order] = depositPaidOrder();
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders', 'commerce.issue-refunds', 'commerce.issue-credit-notes']);
    // The order's brand belongs to the console admin's operator.
    Brand::query()->findOrFail($order->brand_id)->operator()->associate($operator)->save();

    $this->actingAs($admin)
        ->get("http://admin.commerce.test/admin/orders/{$order->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/orders/Show')
            ->where('lines.0.kind', 'product')
            ->where('lines.0.hasDeposit', true)
            ->where('lines.1.kind', OrderLine::KIND_DEPOSIT)
            ->where('lines.1.hasDeposit', false));
});

it('shows the deposit as a line of the buyer\'s order page', function (): void {
    [$order, , , , $user] = depositPaidOrder();

    $this->actingAs($user)->get('/my/orders/'.$order->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.lines.1.label', 'Deposit — Club Mate — 0,5 l')
            ->where('order.lines.1.lineGross', '1.00'));
});

it('puts the deposit on the shop pages as entered, and the net it contains', function (): void {
    depositBrand();
    $variant = depositVariant(['unit_amount_net' => '1.00', 'tax_class' => TaxClass::Standard, 'deposit_gross' => '0.25']);
    depositVariant(['name' => 'Bottle Crate', 'unit_amount_net' => '1.00', 'tax_class' => TaxClass::Standard, 'deposit_gross' => '0.25'], ['label' => 'Crate of 20', 'deposit_gross' => '3.10']);

    $this->get('/shop/'.$variant->product->slug)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('product.depositGross', '0.25')
            // 0.25 ÷ 1.19 = 0.2101 → 0.21
            ->where('product.depositNet', '0.21')
            ->where('product.variants.0.depositGross', '0.25')
            ->where('product.variants.0.depositNet', '0.21'));

    $this->get('/shop')
        ->assertInertia(fn (AssertableInertia $page) => $page
            // By name: the crate sorts before the Club Mate. 3.10 ÷ 1.19 = 2.6050 → 2.61
            ->where('products.0.variants.0.depositGross', '3.10')
            ->where('products.0.variants.0.depositNet', '2.61'));
});

it('keeps the deposit a cart line was created with when the variant is edited later', function (): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $variant = depositVariant();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 2);

    $variant->update(['deposit_gross' => '9.99']);

    expect(CartLine::query()->where('cart_id', $cart->getKey())->sole()->deposit_gross)->toBe('0.50');

    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.lines.1.lineGross', '1.00'));

    expect(Cart::query()->count())->toBe(1);
});

/*
 * D-COM-34 (#597): the deposit is entered gross. Each row: the deposit per
 * unit including VAT, the goods' class, the units, and what the deposit line
 * must carry — net = round(units × gross ÷ (1 + rate), 2), VAT the rest, so
 * the line's gross is exactly units × the deposit — and the per-unit net
 * printed beside it (the closest two-decimal figure, not a factor).
 */
dataset('gross deposits', [
    '0.25 at 19 %, 1 unit' => ['0.25', TaxClass::Standard, 1, '0.21', '0.04', '0.25', '0.21'],
    '0.25 at 19 %, 7 units' => ['0.25', TaxClass::Standard, 7, '1.47', '0.28', '1.75', '0.21'],
    '0.25 at 19 %, 100 units' => ['0.25', TaxClass::Standard, 100, '21.01', '3.99', '25.00', '0.21'],
    '0.25 at 7 %, 1 unit' => ['0.25', TaxClass::Reduced, 1, '0.23', '0.02', '0.25', '0.23'],
    '0.25 at 7 %, 7 units' => ['0.25', TaxClass::Reduced, 7, '1.64', '0.11', '1.75', '0.23'],
    '0.25 at 7 %, 100 units' => ['0.25', TaxClass::Reduced, 100, '23.36', '1.64', '25.00', '0.23'],
    '3.10 at 19 %, 1 unit' => ['3.10', TaxClass::Standard, 1, '2.61', '0.49', '3.10', '2.61'],
    '3.10 at 19 %, 7 units' => ['3.10', TaxClass::Standard, 7, '18.24', '3.46', '21.70', '2.61'],
    '3.10 at 19 %, 100 units' => ['3.10', TaxClass::Standard, 100, '260.50', '49.50', '310.00', '2.61'],
    '3.10 at 7 %, 1 unit' => ['3.10', TaxClass::Reduced, 1, '2.90', '0.20', '3.10', '2.90'],
    '3.10 at 7 %, 7 units' => ['3.10', TaxClass::Reduced, 7, '20.28', '1.42', '21.70', '2.90'],
    '3.10 at 7 %, 100 units' => ['3.10', TaxClass::Reduced, 100, '289.72', '20.28', '310.00', '2.90'],
]);

it('charges exactly units × the gross deposit in the cart and on the order line', function (string $gross, TaxClass $class, int $units, string $net, string $tax, string $lineGross, string $unitNet): void {
    $brand = depositBrand();
    $user = User::factory()->create();
    $variant = depositVariant(
        ['tax_class' => $class, 'unit_amount_net' => '1.00', 'deposit_gross' => $gross],
        ['stock_capacity' => 500],
    );
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, $units);

    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.lines.1.kind', 'deposit')
            ->where('cart.lines.1.lineGross', $lineGross)
            ->where('cart.lines.1.unitAmountGross', $gross)
            ->where('cart.lines.1.unitAmountNet', $unitNet));

    app(PlaceOrderFromCart::class)->handle(
        $cart->fresh(),
        cartCheckoutAccount(),
        cartCheckoutReturnUrl(),
        cartCheckoutBillingParty($user, 'Hauptstraße 1', '10115', 'Berlin', 'DE'),
    );

    $order = Order::query()->sole();
    $deposit = OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', OrderLine::KIND_DEPOSIT)->sole();
    $lines = OrderLine::query()->where('order_id', $order->getKey())->get();
    $sum = static fn (string $column): string => array_reduce(
        $lines->all(),
        static fn (string $carry, OrderLine $line): string => bcadd($carry, (string) $line->{$column}, 2),
        '0.00',
    );

    expect($deposit->quantity)->toBe($units)
        ->and($deposit->tax_rate)->toBe(GermanVat::rateFor($class))
        ->and($deposit->line_gross)->toBe($lineGross)
        ->and($deposit->line_gross)->toBe(bcmul($gross, (string) $units, 2))
        ->and($deposit->line_net)->toBe($net)
        ->and($deposit->line_tax)->toBe($tax)
        ->and($deposit->unit_amount_net)->toBe($unitNet)
        ->and($sum('line_net'))->toBe($order->total_net)
        ->and($sum('line_tax'))->toBe($order->total_tax)
        ->and($sum('line_gross'))->toBe($order->total_gross);
})->with('gross deposits');

it('puts the gross-entered deposit on a valid Rechnung and credits a partial refund at exactly units × the deposit', function (): void {
    depositBrand();
    [$order, $goods, $deposit, $invoice] = depositPaidOrder(100, depositVariant(
        ['tax_class' => TaxClass::Standard, 'unit_amount_net' => '0.50', 'deposit_gross' => '0.25'],
        ['stock_capacity' => 500],
    ));

    // Goods 100 × 0.50 = 50.00 net + 9.50 VAT; deposit 25.00 = 21.01 + 3.99.
    expect($deposit->line_gross)->toBe('25.00')
        ->and($deposit->line_net)->toBe('21.01')
        ->and($deposit->line_tax)->toBe('3.99')
        ->and($invoice->total_net)->toBe('71.01')
        ->and($invoice->total_tax)->toBe('13.49')
        ->and($invoice->total_gross)->toBe('84.50');

    (new GenerateInvoiceDocument($invoice->getKey(), (string) $invoice->brand_id))
        ->handle(app(InvoiceDocumentRenderer::class), app(ActionDispatcher::class));

    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent(Storage::disk('invoices')->get($invoice->refresh()->document_path));

    expect((new ZugferdXsdValidator($reader))->validate()->validationErrors())->toBe([]);

    $reader->firstDocumentTax();
    $reader->getDocumentTax($category, $type, $basis, $calculated, $rate, $exemptionReason, $exemptionCode, $lineBasis, $allowanceBasis, $taxPoint, $dueCode);
    $reader->getDocumentSummation($grandTotal, $duePayable, $lineTotalAmount, $charge, $allowance, $taxBasis, $taxTotal, $rounding, $prepaid);

    expect($reader->nextDocumentTax())->toBeFalse()
        ->and($basis)->toEqualWithDelta(71.01, 0.001)
        ->and($calculated)->toEqualWithDelta(13.49, 0.001)
        ->and($lineTotalAmount)->toEqualWithDelta(71.01, 0.001)
        ->and($taxTotal)->toEqualWithDelta(13.49, 0.001)
        ->and($grandTotal)->toEqualWithDelta(84.50, 0.001);

    app(SettlementAdapterRegistry::class)->register('stripe', DepositRefundSpyAdapter::class);
    $spy = app(DepositRefundSpyAdapter::class);
    app()->instance(DepositRefundSpyAdapter::class, $spy);

    // Seven of the hundred: 3.50 + 0.67 for the goods, and back exactly
    // 7 × 0.25 = 1.75 of the deposit — 3.99 × 7 ÷ 100 = 0.2793 → 0.28 VAT.
    app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'customer-request',
        creditLines: [new CreditNoteLineSelectionData($goods->getKey(), 7)],
    );

    $first = CreditNoteLine::query()->where('order_line_id', $deposit->getKey())->sole();

    expect($first->quantity)->toBe(7)
        ->and($first->line_gross)->toBe('1.75')
        ->and($first->line_net)->toBe('1.47')
        ->and($first->line_tax)->toBe('0.28')
        ->and($spy->refunds)->toBe(['5.92']);

    // The other 93 take the rest of the line to the cent: 23.25 = 93 × 0.25.
    app(RefundOrder::class)->handle(
        $order->fresh(),
        reasonCode: 'customer-request',
        creditLines: [new CreditNoteLineSelectionData($goods->getKey(), 93)],
    );

    $second = CreditNoteLine::query()->where('order_line_id', $deposit->getKey())->whereKeyNot($first->getKey())->sole();

    expect($second->quantity)->toBe(93)
        ->and($second->line_gross)->toBe('23.25')
        ->and($second->line_net)->toBe('19.54')
        ->and($second->line_tax)->toBe('3.71')
        ->and(bcadd((string) $first->line_gross, (string) $second->line_gross, 2))->toBe((string) $deposit->line_gross);
});

it('credits a partial refund of a reduced-rate crate deposit at exactly units × the deposit', function (): void {
    depositBrand();
    [$order, $goods, $deposit] = depositPaidOrder(7, depositVariant(
        ['unit_amount_net' => '10.00', 'deposit_gross' => '3.10'],
    ));

    expect($deposit->line_gross)->toBe('21.70')
        ->and($deposit->line_net)->toBe('20.28')
        ->and($deposit->line_tax)->toBe('1.42');

    app(SettlementAdapterRegistry::class)->register('stripe', DepositRefundSpyAdapter::class);
    app()->instance(DepositRefundSpyAdapter::class, app(DepositRefundSpyAdapter::class));

    app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'customer-request',
        creditLines: [new CreditNoteLineSelectionData($goods->getKey(), 3)],
    );

    $credited = CreditNoteLine::query()->where('order_line_id', $deposit->getKey())->sole();

    // 3 × 3.10 = 9.30; 1.42 × 3 ÷ 7 = 0.6086 → 0.61 VAT.
    expect($credited->line_gross)->toBe('9.30')
        ->and($credited->line_net)->toBe('8.69')
        ->and($credited->line_tax)->toBe('0.61')
        ->and($credited->unit_amount_net)->toBe('2.90');
});

it('turns the deposits entered net into gross when the columns become deposit_gross (D-COM-34)', function (): void {
    depositBrand();
    $standard = depositVariant(['tax_class' => TaxClass::Standard, 'deposit_gross' => null], ['deposit_gross' => null]);
    $reduced = depositVariant(['deposit_gross' => null], ['deposit_gross' => null]);
    $none = ProductVariant::factory()->for($standard->product, 'product')->create(['deposit_gross' => null]);
    $line = CartLine::factory()->create(['tax_class' => TaxClass::Reduced, 'deposit_gross' => null]);

    $migration = require __DIR__.'/../database/migrations/2026_10_30_100000_enter_deposits_gross.php';
    $migration->down();

    // As the editor stored them before: net amounts.
    DB::table('products')->where('id', $standard->product_id)->update(['deposit_net' => '0.21']);
    DB::table('products')->where('id', $reduced->product_id)->update(['deposit_net' => '0.50']);
    DB::table('product_variants')->where('id', $standard->getKey())->update(['deposit_net' => '2.61']);
    DB::table('product_variants')->where('id', $reduced->getKey())->update(['deposit_net' => '2.90']);
    DB::table('product_variants')->where('id', $none->getKey())->update(['deposit_net' => '0.00']);
    DB::table('cart_lines')->where('id', $line->getKey())->update(['deposit_net' => '0.47']);

    $migration->up();

    // net × (1 + rate), half-up: 0.21 × 1.19 = 0.2499 → 0.25; 0.50 × 1.07 = 0.535 → 0.54;
    // 2.61 × 1.19 = 3.1059 → 3.11; 2.90 × 1.07 = 3.103 → 3.10; 0.47 × 1.07 = 0.5029 → 0.50.
    expect(DB::table('products')->where('id', $standard->product_id)->value('deposit_gross'))->toBe('0.25')
        ->and(DB::table('products')->where('id', $reduced->product_id)->value('deposit_gross'))->toBe('0.54')
        ->and(DB::table('product_variants')->where('id', $standard->getKey())->value('deposit_gross'))->toBe('3.11')
        ->and(DB::table('product_variants')->where('id', $reduced->getKey())->value('deposit_gross'))->toBe('3.10')
        ->and(DB::table('product_variants')->where('id', $none->getKey())->value('deposit_gross'))->toBe('0.00')
        ->and(DB::table('cart_lines')->where('id', $line->getKey())->value('deposit_gross'))->toBe('0.50')
        ->and(Schema::hasColumn('products', 'deposit_net'))->toBeFalse();
});

<?php

declare(strict_types=1);

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use horstoeko\zugferd\ZugferdDocumentReader;
use horstoeko\zugferd\ZugferdXsdValidator;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\CreditNoteLineSelectionData;
use Konventix\Commerce\Data\OrderConfirmationMailData;
use Konventix\Commerce\Documents\CreditNoteDocumentRenderer;
use Konventix\Commerce\Documents\InvoiceDocumentRenderer;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Locales\Locales;

/**
 * Spec §11: every place a buyer or a bookkeeper sees the money shows the
 * list price, one row per code, and the total — and the e-invoice states the
 * same as a BG-27 line allowance (reason code 95), checked through the
 * Factur-X reader and the EN 16931 XSD.
 *
 * The fixture: line 1 is 3 × 10.00 net at 19 % with EARLY (1.00 net,
 * 1.19 gross) and CREW (2.00 net, 2.38 gross) — 27.00 net, 5.13 VAT,
 * 32.13 gross, list 35.70 gross; line 2 is one undiscounted 20.00 net
 * (23.80 gross). Order: 47.00 net, 8.93 VAT, 55.93 gross; list 59.50.
 *
 * Helper names prefixed `couponDocuments*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 *
 * @return array{0: Order, 1: OrderLine, 2: OrderLine}
 */
function couponDocumentsOrder(?User $payer = null): array
{
    $factory = Order::factory();

    if ($payer !== null) {
        $factory = $factory->forPayer($payer->getKey());
    }

    $order = $factory->create([
        'settles_type' => 'cart',
        'settles_id' => (string) Str::ulid(),
        'status' => OrderStatus::Paid,
        'paid_at' => now(),
        'currency' => 'EUR',
        'total_net' => '47.00',
        'total_tax' => '8.93',
        'total_gross' => '55.93',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ]);

    $ticket = OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'label' => 'Weekend Ticket',
        'settles_kind' => 'product',
        'settles_ref' => (string) Str::ulid(),
        'quantity' => 3,
        'unit_amount_net' => '10.00',
        'tax_class' => TaxClass::Standard,
        'tax_rate' => '19.00',
        'discount_net' => '3.00',
        'line_net' => '27.00',
        'line_tax' => '5.13',
        'line_gross' => '32.13',
    ]);

    $shirt = OrderLine::factory()->forOrder($order)->create([
        'position' => 2,
        'label' => 'Con Shirt',
        'settles_kind' => 'product',
        'settles_ref' => (string) Str::ulid(),
        'quantity' => 1,
        'unit_amount_net' => '20.00',
        'tax_class' => TaxClass::Standard,
        'tax_rate' => '19.00',
        'discount_net' => '0.00',
        'line_net' => '20.00',
        'line_tax' => '3.80',
        'line_gross' => '23.80',
    ]);

    foreach ([['EARLY', '1.00', '1.19'], ['CREW', '2.00', '2.38']] as [$code, $net, $gross]) {
        $coupon = Coupon::factory()->create([
            'name' => $code,
            'kind' => CouponKind::AmountPerOrder,
            'value' => $gross,
            'combinable' => true,
            'starts_at' => now()->subDay(),
        ]);
        $couponCode = CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'code' => $code]);
        $redemption = CouponRedemption::factory()->create([
            'coupon_id' => $coupon->getKey(),
            'coupon_code_id' => $couponCode->getKey(),
            'payer_user_id' => $payer?->getKey() ?? (string) Str::ulid(),
            'state' => CouponRedemptionState::Spent,
            'order_id' => $order->getKey(),
            'discount_net' => $net,
            'discount_gross' => $gross,
            'currency' => 'EUR',
            'spent_at' => now(),
        ]);
        OrderLineDiscount::factory()->create([
            'order_line_id' => $ticket->getKey(),
            'coupon_redemption_id' => $redemption->getKey(),
            'discount_net' => $net,
            'discount_gross' => $gross,
        ]);
    }

    return [$order->fresh(), $ticket, $shirt];
}

function couponDocumentsInvoice(Order $order): Invoice
{
    return Invoice::factory()->create([
        'order_id' => $order->getKey(),
        'locale' => 'de',
        'total_net' => $order->total_net,
        'total_tax' => $order->total_tax,
        'total_gross' => $order->total_gross,
    ]);
}

/**
 * Every BG-27 of the reader's current position as [amount, isCharge,
 * reasonCode, reason], sorted.
 *
 * @return list<array{0: float, 1: bool, 2: string, 3: string}>
 */
function couponDocumentsAllowances(ZugferdDocumentReader $reader): array
{
    $allowances = [];

    if ($reader->firstDocumentPositionAllowanceCharge()) {
        do {
            $reader->getDocumentPositionAllowanceCharge2($amount, $isCharge, $percent, $basis, $reasonCode, $reason);
            $allowances[] = [round((float) $amount, 2), (bool) $isCharge, (string) $reasonCode, (string) $reason];
        } while ($reader->nextDocumentPositionAllowanceCharge());
    }

    sort($allowances);

    return $allowances;
}

/**
 * The data the renderer handed `$view`, captured the way
 * `InvoiceLocaleFreezeTest` watches it, then rendered as HTML in German.
 */
function couponDocumentsHtml(string $view, Closure $render): string
{
    $captured = null;

    View::composer($view, function ($renderedView) use (&$captured): void {
        $captured ??= $renderedView->getData();
    });

    $render();

    expect($captured)->not->toBeNull();

    return app(Locales::class)->within('de', fn (): string => view($view, $captured)->render());
}

it('states each coupon on an invoice line as a Factur-X line allowance and keeps the list price (BG-27, BT-146, BT-131)', function (): void {
    $this->withBrand();
    [$order] = couponDocumentsOrder();
    $invoice = couponDocumentsInvoice($order);

    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent(app(InvoiceDocumentRenderer::class)->render($invoice));

    expect((new ZugferdXsdValidator($reader))->validate()->validationErrors())->toBe([]);

    expect($reader->firstDocumentPosition())->toBeTrue();
    $reader->getDocumentPositionNetPrice($netPrice, $basisQuantity, $basisUnit);
    $reader->getDocumentPositionLineSummation($lineTotal, $allowanceChargeTotal);

    expect($netPrice)->toEqualWithDelta(10.00, 0.001)
        ->and($lineTotal)->toEqualWithDelta(27.00, 0.001)
        ->and(couponDocumentsAllowances($reader))->toBe([
            [1.0, false, '95', 'Rabatt EARLY'],
            [2.0, false, '95', 'Rabatt CREW'],
        ]);

    expect($reader->nextDocumentPosition())->toBeTrue()
        ->and(couponDocumentsAllowances($reader))->toBe([]);

    // The document totals are untouched: line allowances never reach BT-107.
    $reader->getDocumentSummation($grandTotal, $duePayable, $sumOfLines, $charge, $allowance, $taxBasis, $tax, $rounding, $prepaid);

    expect($sumOfLines)->toEqualWithDelta(47.00, 0.001)
        ->and($grandTotal)->toEqualWithDelta(55.93, 0.001);
});

it('prints the list amount and one discount row per code on the invoice PDF', function (): void {
    $this->withBrand();
    [$order] = couponDocumentsOrder();
    $invoice = couponDocumentsInvoice($order);

    $html = couponDocumentsHtml('commerce::invoices.document', fn () => app(InvoiceDocumentRenderer::class)->render($invoice));

    expect($html)->toContain('Rabatt (EARLY)')
        ->toContain('Rabatt (CREW)')
        // 3 × 10.00 list, then −1.00 and −2.00 net: 27.00 is what was charged.
        ->toContain("30,00\u{a0}€")
        ->toContain("−1,00\u{a0}€")
        ->toContain("−2,00\u{a0}€");
});

it('carries a credited line\'s share of the allowance onto the credit note, in the XML and on the PDF', function (): void {
    $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    [$order, $ticket] = couponDocumentsOrder();
    couponDocumentsInvoice($order);

    // One of three units: 27.00 × 1 ÷ 3 = 9.00 net, so 1.00 of the allowance.
    $note = app(IssueCreditNote::class)->handle(
        order: $order,
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [new CreditNoteLineSelectionData($ticket->getKey(), 1)],
    );

    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent(app(CreditNoteDocumentRenderer::class)->render($note->refresh()));

    expect((new ZugferdXsdValidator($reader))->validate()->validationErrors())->toBe([]);

    expect($reader->firstDocumentPosition())->toBeTrue();
    $reader->getDocumentPositionNetPrice($netPrice, $basisQuantity, $basisUnit);
    $reader->getDocumentPositionLineSummation($lineTotal, $allowanceChargeTotal);

    expect($netPrice)->toEqualWithDelta(10.00, 0.001)
        ->and($lineTotal)->toEqualWithDelta(9.00, 0.001)
        ->and(couponDocumentsAllowances($reader))->toBe([[1.0, false, '95', 'Rabatt EARLY, CREW']]);

    $html = couponDocumentsHtml('commerce::credit-notes.document', fn () => app(CreditNoteDocumentRenderer::class)->render($note->refresh()));

    expect($html)->toContain('Rabatt (EARLY, CREW)')
        ->toContain("10,00\u{a0}€")
        ->toContain("−1,00\u{a0}€");
});

it('labels a credited allowance plain "Rabatt" when no code is mapped to the line, in the XML and on the PDF', function (): void {
    $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    [$order, $ticket] = couponDocumentsOrder();
    couponDocumentsInvoice($order);
    OrderLineDiscount::query()->where('order_line_id', $ticket->getKey())->delete();

    $note = app(IssueCreditNote::class)->handle(
        order: $order,
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [new CreditNoteLineSelectionData($ticket->getKey(), 1)],
    );

    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent(app(CreditNoteDocumentRenderer::class)->render($note->refresh()));

    expect($reader->firstDocumentPosition())->toBeTrue()
        ->and(couponDocumentsAllowances($reader))->toBe([[1.0, false, '95', 'Rabatt']]);

    $html = couponDocumentsHtml('commerce::credit-notes.document', fn () => app(CreditNoteDocumentRenderer::class)->render($note->refresh()));

    expect($html)->toContain('Rabatt')
        ->not->toContain('Rabatt ()');
});

it('mails the list price per line, the subtotal, one row per code and the total', function (): void {
    $brand = $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    $payer = orderMailsRecipient($brand->getKey());
    [$order] = couponDocumentsOrder($payer);
    $order->forceFill(['status' => OrderStatus::Pending, 'paid_at' => null])->save();

    event(new OrderPlaced(
        orderId: $order->getKey(),
        brandId: $brand->getKey(),
        settlesType: 'cart',
        settlesId: $order->settles_id,
        totalNet: '47.00',
        totalGross: '55.93',
        currency: 'EUR',
        placedAt: now()->toIso8601String(),
    ));

    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job): bool {
        $payload = $job->message->payload->toArray();

        return $job->message->templateKey === 'commerce.order-confirmation'
            && $payload['lines'][0]['lineGross'] === '35.70'
            && $payload['lines'][1]['lineGross'] === '23.80'
            && $payload['subtotalGross'] === '59.50'
            && $payload['coupons'] === [
                ['code' => 'EARLY', 'discountGross' => '1.19'],
                ['code' => 'CREW', 'discountGross' => '2.38'],
            ]
            && $payload['totalGross'] === '55.93';
    });

    $body = app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'payer@example.test',
        recipientLocale: 'de',
        templateKey: 'commerce.order-confirmation',
        payload: new OrderConfirmationMailData(
            orderNumberShort: 'ABCD1234',
            recipientName: null,
            placedAt: '28.08.2026 10:00',
            lines: [['label' => 'Weekend Ticket', 'quantity' => 3, 'lineGross' => '35.70']],
            totalGross: '32.13',
            currency: 'EUR',
            paid: true,
            reservationUntil: null,
            ordersUrl: 'https://brand.example.test/my/orders',
            orderUrl: 'https://brand.example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
            subtotalGross: '35.70',
            coupons: [['code' => 'EARLY', 'discountGross' => '1.19'], ['code' => 'CREW', 'discountGross' => '2.38']],
        ),
        channel: Channel::Mail->value,
    ))->body;

    expect($body)->toContain('Zwischensumme: 35.70 EUR')
        ->toContain('Rabatt (EARLY): −1.19 EUR')
        ->toContain('Rabatt (CREW): −2.38 EUR')
        ->toContain('Gesamt: <strong>32.13 EUR</strong>');
});

it('shows the subtotal, one row per code and each line at its list price on My orders', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    [$order] = couponDocumentsOrder($me);

    $this->actingAs($me)
        ->get('/my/orders/'.$order->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('commerce/my/Show')
            ->where('order.totalGross', '55.93')
            ->where('order.subtotalGross', '59.50')
            ->has('order.coupons', 2)
            ->where('order.coupons.0.code', 'EARLY')
            ->where('order.coupons.0.discountGross', '1.19')
            ->where('order.coupons.1.code', 'CREW')
            ->where('order.lines.0.listGross', '35.70')
            ->where('order.lines.0.lineGross', '32.13')
            ->where('order.lines.1.listGross', '23.80'));
});

it('shows each line\'s discounts and codes on the console order page', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    [$order] = couponDocumentsOrder();

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders/'.$order->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/orders/Show')
            ->where('lines.0.listGross', '35.70')
            ->where('lines.0.lineGross', '32.13')
            ->has('lines.0.discounts', 2)
            ->where('lines.0.discounts.0.code', 'EARLY')
            ->where('lines.0.discounts.0.discountNet', '1.00')
            ->where('lines.0.discounts.0.discountGross', '1.19')
            ->where('lines.1.listGross', '23.80')
            ->has('lines.1.discounts', 0));
});

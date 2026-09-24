<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Listeners\IssueInvoiceOnOrderPaid;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\InvoiceNumberRange;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * #295: an order copied by hand from Eventula is a paid sale settled
 * outside this instance (ADR-0058). It must never draw a GoBD invoice
 * number (ADR-0031: the series is gapless and begins with the first
 * Konventix sale), by any path.
 */

/**
 * A paid legacy order *with* a billing party and one line, under the
 * small-amount ceiling — so every other guard in `IssueInvoiceOnOrderPaid`
 * would let it through, and only the legacy marker can stop it.
 */
function legacyOrderWithBillingParty(): Order
{
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create([
        'settles_type' => 'cart',
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => '119.00',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'label' => 'LAN-Ticket',
        'unit_amount_net' => '100.00',
        'tax_rate' => '19.00',
        'line_net' => '100.00',
        'line_tax' => '19.00',
        'line_gross' => '119.00',
    ]);

    // Re-read so the DB defaults (tax_treatment, price_display) are set,
    // as IssueInvoice would see a real row.
    return $order->fresh();
}

it('marks a legacy order through the factory state and isLegacy()', function (): void {
    paidInvoiceBrand();

    $legacy = Order::factory()->legacy('eventula', 'purchase:4711')->create()->fresh();
    $ordinary = Order::factory()->paid()->create()->fresh();

    expect($legacy->isLegacy())->toBeTrue()
        ->and($legacy->legacy_source)->toBe('eventula')
        ->and($legacy->legacy_reference)->toBe('purchase:4711')
        ->and($legacy->status->value)->toBe('paid')
        ->and($legacy->paid_at?->isPast())->toBeTrue()
        ->and($ordinary->isLegacy())->toBeFalse()
        ->and($ordinary->legacy_source)->toBeNull()
        ->and($ordinary->legacy_reference)->toBeNull();
});

it('issues no invoice and draws no number when OrderPaid is replayed for a legacy order', function (): void {
    $brand = paidInvoiceBrand();
    $order = legacyOrderWithBillingParty();
    Log::spy();

    app(IssueInvoiceOnOrderPaid::class)->handle(new OrderPaid(
        orderId: $order->id,
        brandId: $brand->id,
        settlesType: $order->settles_type,
        settlesId: $order->settles_id,
        amountPaid: $order->total_gross,
        currency: $order->currency,
        paidAt: now()->toIso8601String(),
        settlementMethod: 'stripe',
    ));

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceNumberRange::query()->count())->toBe(0);

    Log::shouldHaveReceived('info')
        ->with('Order settled outside this instance; no invoice is issued.', [
            'order_id' => $order->id,
            'brand_id' => $brand->id,
            'legacy_source' => 'eventula',
        ])
        ->once();
});

it('refuses a direct IssueInvoice call for a legacy order without drawing a number', function (): void {
    $brand = paidInvoiceBrand();
    $order = legacyOrderWithBillingParty();
    $seller = app(OperatorSettings::class)->sellerForBrand($brand->id);

    expect(fn () => app(IssueInvoice::class)->handle(
        $order,
        $order->billing_party,
        $seller,
        termsDays: 0,
        paid: new PaymentSnapshotData(
            paidAt: now()->toIso8601String(),
            provider: 'stripe',
            paymentReference: null,
        ),
    ))->toThrow(RuntimeException::class, "Order [{$order->id}] was settled outside this instance (eventula); no invoice may be issued for it.");

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceNumberRange::query()->count())->toBe(0);
});

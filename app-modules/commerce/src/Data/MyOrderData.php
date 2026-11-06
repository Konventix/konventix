<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Konventix\Commerce\Cart\ProductPageUrls;
use Konventix\Commerce\Coupons\OrderDiscounts;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Settlement\PayLink;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One order as its payer sees it in "my orders" (ADR-0009, ADR-0044): what it
 * settles, what it costs, whether it is paid, and the invoice if there is one.
 *
 * `documentUrl` is a temporary signed link minted here, inside the render
 * that already established the reader is the payer — the same shape the
 * per-registration slot uses, for the same reason.
 *
 * `lines` is the per-line breakdown (Task 11): a cart order settles a mix
 * of products and registrations, so the order-level summary alone no
 * longer says enough — `$order->lines` must already be eager-loaded, the
 * way `MyOrdersController` loads it for the whole list.
 *
 * `invoicePaid` (ADR-0048) is whether the invoice — if there is one —
 * carries a payment snapshot, so the page can label its document button
 * "Rechnung (bezahlt)" rather than "Rechnung".
 *
 * `payUrl` is `Settlement\PayLink`'s answer (GitLab #5): where this order
 * is paid while it still owes money, shared with the two mails so the page
 * and the mail never name different places. A cart order gets one now — it
 * is how a failed shop payment is retried without shopping again.
 *
 * `creditNotes` (ADR-0048 point 2, Task 3): every Gutschrift issued against
 * this order, newest last — a refund of a paid order leaves one behind, and
 * the payer must be able to find it beside the invoice it corrects. Default
 * empty array so every existing `ofOrder()` call site stays valid
 * (additive-only payload changes, global constraints D-BATCH-7).
 *
 * `settledExternally` (#295): set for an order copied in from a predecessor
 * system (`Order::isLegacy()`). Such an order was paid elsewhere and carries
 * no invoice of ours, so for it `invoiceNumber`, `documentUrl` and `payUrl`
 * are null and `invoicePaid` false whatever `$invoice` holds — the page
 * says where and when it was paid instead.
 */
#[TypeScript]
final class MyOrderData extends Data
{
    /**
     * @param  list<MyOrderLineData>  $lines
     * @param  list<MyCreditNoteData>  $creditNotes
     */
    public function __construct(
        public readonly string $id,
        public readonly string $placedAt,
        public readonly string $settlesType,
        public readonly string $settlesId,
        public readonly string $settlesLabel,
        public readonly OrderStatus $status,
        public readonly string $currency,
        public readonly string $totalGross,
        public readonly ?string $invoiceNumber,
        public readonly bool $invoicePaid,
        public readonly ?string $payUrl,
        public readonly ?string $documentUrl,
        public readonly array $lines,
        public readonly array $creditNotes = [],
        public readonly ?MySettledExternallyData $settledExternally = null,
    ) {}

    /**
     * The payer's whole list: each order with its newest invoice and its credit
     * notes, both looked up once for the page by the caller.
     *
     * @param  Collection<int, Order>  $orders  with their lines loaded
     * @param  Collection<int|string, Invoice>  $invoices  keyed by order id
     * @param  Collection<array-key, EloquentCollection<int, CreditNote>>  $creditNotes  grouped by order id, oldest first
     * @return list<self>
     */
    public static function ofOrders(Collection $orders, Collection $invoices, Collection $creditNotes): array
    {
        return array_values($orders->map(static function (Order $order) use ($invoices, $creditNotes): self {
            /** @var list<CreditNote> $orderCreditNotes */
            $orderCreditNotes = $creditNotes->get($order->getKey(), collect())->values()->all();

            return self::ofOrder($order, $invoices->get($order->getKey()), $orderCreditNotes);
        })->all());
    }

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     *
     * @param  list<CreditNote>  $creditNotes
     */
    public static function ofOrder(Order $order, ?Invoice $invoice, array $creditNotes = [], ?OrderDiscounts $discounts = null): self
    {
        $firstLine = $order->lines->first();

        // Not `$firstLine?->label ?? ...`: Larastan mistypes
        // `Collection::first()` here as never-null, which makes the nullsafe
        // form a phpstan false positive (`nullsafe.neverNull`) — an explicit
        // null check sidesteps it without changing the behaviour.
        $settlesLabel = $firstLine !== null
            ? $firstLine->label
            : str_replace('_', ' ', ucfirst($order->settles_type));

        // #295: a legacy order never offers an invoice or a pay link, even
        // if an invoice row sits beside it against every guard.
        $legacy = $order->isLegacy();
        if ($legacy) {
            $invoice = null;
        }

        $payLink = $legacy ? null : app(PayLink::class)->forOrder($order);
        $productUrls = app(ProductPageUrls::class)->forVariantIds(
            $order->lines->where('settles_kind', 'product')->pluck('settles_ref'),
        );

        return new self(
            id: $order->getKey(),
            placedAt: $order->created_at?->toIso8601String() ?? now()->toIso8601String(),
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            settlesLabel: $settlesLabel,
            status: $order->status,
            currency: $order->currency,
            totalGross: $order->total_gross,
            invoiceNumber: $invoice?->invoice_number,
            invoicePaid: $invoice?->paid_at !== null,
            // GitLab #5: the same rule the confirmation and payment-failed
            // mails follow (`Settlement\PayLink`) — a registration order's
            // public checkout, every other order's own `/pay/order/{order}`
            // page, and null once nothing is owed. Before #5 a cart order
            // got no link at all and this page had no way back to a failed
            // payment (review 6 finding 4).
            payUrl: $payLink === null
                ? null
                : route($payLink['route'], $payLink['parameters'], absolute: false),
            documentUrl: $invoice?->document_path === null ? null : URL::temporarySignedRoute(
                'commerce.my.invoice.document',
                now()->addMinutes(30),
                ['invoice' => $invoice->getKey()],
                absolute: false,
            ),
            lines: array_values($order->lines->map(fn (OrderLine $line): MyOrderLineData => MyOrderLineData::ofLine(
                $line,
                $productUrls,
                $discounts?->grossForLine((string) $line->getKey()) ?? '0.00',
            ))->all()),
            creditNotes: array_map(
                fn (CreditNote $creditNote): MyCreditNoteData => MyCreditNoteData::ofCreditNote($creditNote),
                $creditNotes,
            ),
            settledExternally: $legacy ? new MySettledExternallyData(
                source: (string) $order->legacy_source,
                // paid_at is always set on a legacy row; created_at is the
                // fallback for a row written without it.
                settledAt: ($order->paid_at ?? $order->created_at ?? now())->toIso8601String(),
            ) : null,
        );
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PayeeAccountData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\InvoiceIssued;
use Konventix\Commerce\Jobs\GenerateInvoiceDocument;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Data\OperatorSellerData;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use RuntimeException;

/**
 * Issues the invoice for an order (ADR-0031): draws the gapless number,
 * snapshots amounts and both parties, computes the due date from the
 * declared payment term, and emits `InvoiceIssued`. From this row's
 * creation on, nothing about it may change — the ZUGFeRD document is
 * rendered *from* this snapshot by `GenerateInvoiceDocument`, dispatched
 * after the surrounding transaction commits so a rollback never leaves an
 * orphaned archive file.
 *
 * Idempotent per order (ADR-0048): at most one invoice ever exists for a
 * given `order_id` — an invoice-settled order already has one from
 * placement, and `IssueInvoiceOnOrderPaid` must not create a second one
 * when the same order pays later, or when `OrderPaid` is replayed. The
 * order row is locked (`lockForUpdate`) *inside* the transaction, before
 * the existence check: `RecordPaymentSuccess::settleOrder()` already holds
 * this same lock for the `OrderPaid` path, but a manual booking
 * (`ManualSettlementAdapter::markOrderPaid()`) takes no lock of its own
 * before calling in, so two concurrent operator double-submits must
 * serialize here — the second call blocks until the first transaction
 * commits, then finds the invoice the first one just issued and returns
 * it, rather than both racing the existence check and drawing two numbers
 * for the same order.
 *
 * `$paid`, when given, is what turns this into ADR-0048's paid Rechnung:
 * the due date collapses to the issue date — the money already landed, so
 * there is nothing left to be due — and the payment snapshot is written
 * onto the row at the same moment as everything else, never as a later
 * edit (ADR-0031 immutability).
 *
 * The invoice speaks the payer's effective locale at the moment it is
 * issued (ADR-0068 §6) — the payer, then the brand, then the operator — and
 * stores it in `locale`, which every later render reads. The one piece of
 * translated text snapshotted onto the row, the `paid_via` label, is
 * translated in that same locale here, so the row and its document never
 * speak two languages.
 *
 * A legacy order — a sale settled outside this instance (#295) — is refused
 * with a `RuntimeException` before anything is locked or drawn.
 *
 * `$payeeAccount` and `$dueOn` (ADR-0071 point 5) are the bank transfer
 * case: the brand's account snapshotted onto the open invoice, and the
 * order's `settlement_due_on` as the due date. Both are ignored for an
 * invoice issued paid.
 */
final class IssueInvoice implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::IssueInvoices;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly DrawInvoiceNumber $drawInvoiceNumber,
        private readonly LocaleResolver $localeResolver,
        private readonly Locales $locales,
    ) {}

    public function handle(
        Order $order,
        BillingPartyData $billingParty,
        OperatorSellerData $seller,
        int $termsDays,
        ?PaymentSnapshotData $paid = null,
        ?PayeeAccountData $payeeAccount = null,
        ?string $dueOn = null,
    ): Invoice {
        // #295: never draw a number for a sale settled outside this
        // instance (ADR-0031, ADR-0058). A throw, not a log: this method
        // promises an Invoice, and there is none to give.
        if ($order->isLegacy()) {
            throw new RuntimeException("Order [{$order->id}] was settled outside this instance ({$order->legacy_source}); no invoice may be issued for it.");
        }

        return DB::transaction(function () use ($order, $billingParty, $seller, $termsDays, $paid, $payeeAccount, $dueOn): Invoice {
            // Lock first, then check (see class docblock): a second,
            // concurrent call for the same order blocks here rather than
            // racing the existence check below.
            Order::withoutBrandScope()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $existing = Invoice::withoutBrandScope()->where('order_id', $order->id)->first();

            if ($existing !== null) {
                return $existing;
            }

            $issuedOn = now()->toDateString();
            $locale = $this->localeResolver->forUserId($order->payer_user_id, $order->brand_id);

            $attributes = [
                'order_id' => $order->id,
                'invoice_number' => $this->drawInvoiceNumber->handle($order->brand_id),
                'issued_on' => $issuedOn,
                // Paid at issuance: nothing is still owed, so the due date
                // is the issue date itself rather than a computed term. An
                // explicit `dueOn` (ADR-0071: the bank transfer's own
                // deadline, counted in the brand's calendar) wins over the
                // UTC `termsDays` arithmetic so the two cannot differ by a day.
                'due_on' => $paid !== null ? $issuedOn : ($dueOn ?? now()->addDays($termsDays)->toDateString()),
                'currency' => $order->currency,
                'total_net' => $order->total_net,
                'total_tax' => $order->total_tax,
                'total_gross' => $order->total_gross,
                'tax_treatment' => $order->tax_treatment,
                'price_display' => $order->price_display,
                'billing_party' => $billingParty,
                'seller' => $seller,
                'locale' => $locale,
                // Only an open invoice tells the payer where to transfer to.
                'payee_account' => $paid === null ? $payeeAccount : null,
            ];

            if ($paid !== null) {
                $attributes['paid_at'] = $paid->paidAt;
                $attributes['paid_via'] = $this->locales->within($locale, fn (): string => ProviderLabels::labelWithMethod($paid->provider, $paid->method));
                $attributes['paid_provider'] = $paid->provider;
                $attributes['paid_method'] = $paid->method;
                $attributes['payment_reference'] = $paid->paymentReference;
            }

            $invoice = new Invoice($attributes);
            // brand_id from the order, not ambient context — issuance may run
            // outside any resolved brand (queued replay, operator host).
            $invoice->brand_id = $order->brand_id;
            $invoice->save();

            event(new InvoiceIssued(
                invoiceId: $invoice->id,
                orderId: $order->id,
                brandId: $order->brand_id,
                settlesType: $order->settles_type,
                settlesId: $order->settles_id,
                invoiceNumber: $invoice->invoice_number,
                issuedOn: $invoice->issued_on->toDateString(),
                dueOn: $invoice->due_on->toDateString(),
                totalGross: $invoice->total_gross,
                currency: $invoice->currency,
            ));

            GenerateInvoiceDocument::dispatch($invoice->id, $invoice->brand_id)->afterCommit();

            return $invoice;
        });
    }
}

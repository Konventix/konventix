<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PayeeAccountData;
use Konventix\Commerce\Documents\InvoiceWithholding;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * ADR-0071 point 5: a bank transfer order issues its Rechnung at
 * placement, open, so the payment reference can be the invoice number —
 * the number the bookkeeper matches the statement on. ADR-0048's "one
 * Rechnung per order" holds: an order that already has an open one gets it
 * back, whether the payer reloaded, switched away and back, or an operator
 * adds the missing address later — its payee snapshot wins over a bank
 * detail edited since (ADR-0031).
 *
 * - An order already holding a **paid** invoice (an ADR-0057 repayment
 *   after a reversal) issues nothing and answers null: that document
 *   belongs to the first payment, and the payer's reference is the order
 *   reference, exactly as on the held path.
 * - Due date: the order's `settlement_due_on` (the brand's calendar,
 *   #357), passed explicitly so the invoice and the page agree to the day;
 *   the window in days goes along as `termsDays`.
 * - Payee: the account the pending payment was started on
 *   (`SettlementInstructions::accountOf()`, pinned to the payment's brand,
 *   ADR-0010), snapshotted onto the invoice (`PayeeAccountData`, ADR-0031).
 *   A row that names no account issues nothing rather than an open
 *   invoice with nowhere to pay.
 * - Withheld exactly like the paid path (`InvoiceWithholding`): legacy,
 *   no billing party, or above the §33 UStDV ceiling without a postal
 *   address — the reference is then the order reference until the address
 *   arrives (`AddBillingAddressToOrder`).
 *
 * Null when the order is neither pending nor payment-reversed, does not
 * await a bank transfer, holds a paid invoice, or the invoice is withheld;
 * nothing is ever issued paid here.
 */
final class IssueInvoiceAtPlacement implements AuthorizesRows, AuthorizingAction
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
        private readonly IssueInvoice $issueInvoice,
        private readonly OperatorSettings $operatorSettings,
        private readonly InvoiceWithholding $withholding,
        private readonly SettlementInstructions $instructions,
    ) {}

    public function handle(Order $order): ?Invoice
    {
        // Only an order still owed: a cancelled (or refunded, or paid) order
        // whose pending bank row went stale gets no open invoice — not from
        // the start, and not from `AddBillingAddressToOrder` either.
        if (! in_array($order->status, [OrderStatus::Pending, OrderStatus::PaymentReversed], true)) {
            return null;
        }

        $payment = $order->pendingDeferredPayment();

        if ($payment === null || $payment->provider !== SettlementAccount::PROVIDER_BANK_TRANSFER) {
            return null;
        }

        // The open invoice is reused (a switch back to transfer, a retrofit
        // replay); any other invoice of the order — the paid one of a
        // reversed order's first payment — means none is issued at all
        // (ADR-0048: one per order). Brand-pinned, newest first (ADR-0010).
        $open = $this->instructions->openInvoiceOf($order);

        if ($open !== null) {
            return $open;
        }

        $hasInvoice = Invoice::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('brand_id', $order->brand_id)
            ->exists();

        if ($hasInvoice) {
            return null;
        }

        $reason = $this->withholding->reasonFor($order);

        if ($reason !== null) {
            Log::warning('Bank transfer order started without what its invoice needs; the invoice waits.', [
                'order_id' => $order->getKey(),
                'brand_id' => $order->brand_id,
                'reason' => $reason,
            ]);

            return null;
        }

        $account = $this->instructions->accountOf($payment);
        $details = $account === null ? null : BankTransferDetailsData::ofDetails($account->details ?? []);

        // The same test `SettlementInstructions` applies before it shows a
        // payee: a row naming no holder or IBAN is no account to pay to.
        if ($details === null || trim($details->iban) === '' || trim($details->accountHolder) === '') {
            Log::warning('Bank transfer payment names no payable account; no placement invoice.', [
                'order_id' => $order->getKey(),
                'payment_id' => $payment->getKey(),
            ]);

            return null;
        }

        /** @var BillingPartyData $party InvoiceWithholding found no NO_BILLING_PARTY, so it is set. */
        $party = $order->billing_party;

        return $this->issueInvoice->handle(
            $order,
            $party,
            $this->operatorSettings->sellerForBrand($order->brand_id),
            termsDays: $details->paymentWindowDays,
            payeeAccount: PayeeAccountData::ofBankTransferDetails($details),
            dueOn: $order->settlement_due_on?->toDateString(),
        );
    }
}

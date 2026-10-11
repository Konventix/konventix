<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\BankTransferInstructionsData;
use Konventix\Commerce\Data\OnSiteDetailsData;
use Konventix\Commerce\Data\OnSiteInstructionsData;
use Konventix\Commerce\Data\PayeeAccountData;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * The one answer to "what does this payer need to pay this order"
 * (ADR-0071 points 5 and 6, spec §5). The order page, the confirmation and
 * reminder mails, and the reversal mail (#188) all ask here.
 *
 * Bank transfer: the account is the invoice's own snapshot once the
 * placement invoice exists (what the payer holds on paper must be what the
 * page says, ADR-0031), otherwise the settlement row the pending payment
 * was started on. The reference is the invoice number, the number the
 * bookkeeper matches on; while the invoice is held for a missing postal
 * address (§33 UStDV) it is the order reference instead.
 *
 * "The invoice" is always `openInvoiceOf()`: a paid or Storno'd invoice
 * never names the reference, the payee or the attachment (Ruling D).
 *
 * Every read escapes the brand scope and pins the order's own brand
 * instead: mails run in queue workers and on the admin host (ADR-0010).
 */
final class SettlementInstructions
{
    public function __construct(private readonly OfferedSettlementAccounts $offered) {}

    /**
     * The short order reference every Commerce mail already names
     * (`orderNumberShort`) — what the payer says at the desk.
     */
    public static function orderReference(Order $order): string
    {
        return self::referenceOf((string) $order->getKey());
    }

    /**
     * The same reference from an order id alone, for a caller that holds a
     * row's `order_id` and not the order.
     */
    public static function referenceOf(string $orderId): string
    {
        return strtoupper(substr($orderId, -8));
    }

    /**
     * The settlement row a payment was started on, read across the brand
     * scope but only inside the payment's own brand (ADR-0010): a row id
     * that points into another brand answers null, never that brand's
     * account.
     */
    public function accountOf(Payment $payment): ?SettlementAccount
    {
        if ($payment->settlement_account_id === null) {
            return null;
        }

        return SettlementAccount::withoutBrandScope()
            ->whereKey($payment->settlement_account_id)
            ->where('brand_id', $payment->brand_id)
            ->first();
    }

    public function bankTransferFor(Order $order): ?BankTransferInstructionsData
    {
        $payment = $order->pendingDeferredPayment();

        if ($payment === null || $payment->provider !== SettlementAccount::PROVIDER_BANK_TRANSFER) {
            return null;
        }

        $invoice = $this->openInvoiceOf($order);
        $payee = $invoice->payee_account ?? $this->payeeOfPayment($payment);

        if ($payee === null) {
            return null;
        }

        return $this->build(
            $payee,
            (string) $payment->amount,
            $payment->currency,
            $order->settlement_due_on?->toDateString(),
            $invoice,
            $order,
        );
    }

    /**
     * ADR-0057 point 3: a reversed order may be repaid by transfer. The
     * brand's live `bank_transfer` row names the account (the reversal mail
     * of ADR-0057 point 8 reads it here, #188); the amount is what was
     * reversed; the deadline is the reversal's own, stated by that mail.
     */
    public function bankTransferForRepayment(Order $order, string $amount): ?BankTransferInstructionsData
    {
        $account = $this->offered->forBrand($order->brand_id)
            ->firstWhere('provider', SettlementAccount::PROVIDER_BANK_TRANSFER);

        if (! $account instanceof SettlementAccount) {
            return null;
        }

        $payee = $this->payeeOf($account);

        if ($payee === null) {
            return null;
        }

        return $this->build($payee, $amount, $order->currency, null, $this->openInvoiceOf($order), $order);
    }

    public function onSiteFor(Order $order): ?OnSiteInstructionsData
    {
        $payment = $order->pendingDeferredPayment();

        if ($payment === null || $payment->provider !== SettlementAccount::PROVIDER_ON_SITE) {
            return null;
        }

        $account = $this->accountOf($payment);

        return new OnSiteInstructionsData(
            amount: (string) $payment->amount,
            currency: $payment->currency,
            reference: self::orderReference($order),
            instructions: $account === null ? null : OnSiteDetailsData::ofDetails($account->details ?? [])->instructions,
        );
    }

    public function giroCodeFor(BankTransferInstructionsData $instructions): ?GiroCodePayload
    {
        return GiroCodePayload::forTransfer(
            accountHolder: $instructions->accountHolder,
            iban: $instructions->iban,
            bic: $instructions->bic,
            amount: $instructions->amount,
            currency: $instructions->currency,
            remittance: $instructions->purpose,
        );
    }

    private function build(
        PayeeAccountData $payee,
        string $amount,
        string $currency,
        ?string $dueOn,
        ?Invoice $invoice,
        Order $order,
    ): BankTransferInstructionsData {
        return new BankTransferInstructionsData(
            accountHolder: $payee->accountHolder,
            iban: $payee->iban,
            ibanGrouped: $payee->ibanGrouped(),
            bic: $payee->bic,
            bankName: $payee->bankName,
            amount: self::twoPlaces($amount),
            currency: $currency,
            dueOn: $dueOn,
            purpose: $invoice->invoice_number ?? self::orderReference($order),
            purposeIsInvoiceNumber: $invoice !== null,
        );
    }

    /**
     * The amount with exactly two decimals, as the page and the GiroCode
     * print it. A value that is not a number is passed through untouched
     * rather than thrown on: `GiroCodePayload::forTransfer()` already
     * refuses it, and a mail must not fail over a formatting step.
     */
    private static function twoPlaces(string $amount): string
    {
        return is_numeric($amount) ? bcadd($amount, '0', 2) : $amount;
    }

    /**
     * The order's open invoice: issued, not paid, not cancelled by a Storno
     * (`IssueCreditNote::REASON_CANCELLATION`), pinned to the order's brand
     * (ADR-0010), the latest issued where several qualify. A paid invoice
     * from before an ADR-0057 reversal belongs to the first payment and is
     * never the reference, the payee or the attachment of a repayment.
     */
    public function openInvoiceOf(Order $order): ?Invoice
    {
        return Invoice::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('brand_id', $order->brand_id)
            ->whereNull('paid_at')
            ->whereNotExists(fn (QueryBuilder $creditNotes): QueryBuilder => $creditNotes
                ->select(DB::raw('1'))
                ->from('credit_notes')
                ->whereColumn('credit_notes.invoice_id', 'invoices.id')
                ->where('credit_notes.reason_code', IssueCreditNote::REASON_CANCELLATION))
            ->latest('issued_on')
            ->orderByDesc('id')
            ->first();
    }

    private function payeeOfPayment(Payment $payment): ?PayeeAccountData
    {
        $account = $this->accountOf($payment);

        return $account === null ? null : $this->payeeOf($account);
    }

    /**
     * Null for a row whose details name no account — never an empty block.
     */
    public function payeeOf(SettlementAccount $account): ?PayeeAccountData
    {
        $details = BankTransferDetailsData::ofDetails($account->details ?? []);

        if (trim($details->iban) === '' || trim($details->accountHolder) === '') {
            return null;
        }

        return PayeeAccountData::ofBankTransferDetails($details);
    }
}

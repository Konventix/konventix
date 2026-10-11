<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\InvoiceMailData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Messaging\Actions\ResolveBrandTimezone;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Data\AttachmentData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Spatie\LaravelData\DataCollection;

/**
 * Sends the issued invoice to its billing party through Messaging — the
 * last hop of the invoice-settled exhibitor flow (Phase 2 definition of
 * done). Called by `GenerateInvoiceDocument` once the ZUGFeRD archive is
 * sealed, so the attachment is always the byte-identical archive copy
 * (ADR-0031), never a re-render.
 *
 * The recipient is the billing party from the invoice snapshot, which may
 * have no user account behind it — `recipientId` is therefore null and the
 * explicit email carries the address (see SendMessageRequest's docblock;
 * this is the designed case, not a workaround). The brand travels
 * explicitly: this runs in a queue worker where no brand is ambient.
 *
 * A billing party without an email is logged and skipped, not an error:
 * `settlement: invoice` submissions require one (`guardBillingParty`), but
 * an operator-created order might not — the invoice still exists and can
 * be downloaded from the console.
 *
 * ADR-0048: a paid invoice (`Invoice::isPaid()`) mails through
 * `commerce.invoice-paid` instead of `commerce.invoice-issued` — two
 * template keys rather than one branching on a `$paid` payload field, so
 * a per-brand override of either wording stays a plain template with no
 * conditional of its own (`.ai/rules/app-modules-src.md`).
 *
 * ADR-0071 point 5: an open invoice whose order awaits a bank transfer is
 * handed to `SendSettlementInstructions::handle()` instead —
 * that mail carries this PDF plus the transfer block and GiroCode. Should
 * it not go out, the invoice mail below is the fallback, so the Rechnung
 * is never left undelivered.
 */
final class SendInvoiceMail implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    private const string TEMPLATE_KEY_OPEN = 'commerce.invoice-issued';

    private const string TEMPLATE_KEY_PAID = 'commerce.invoice-paid';

    public static function capability(): BackedEnum
    {
        return Permission::IssueInvoices;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly SendMessage $sendMessage,
        // One instance per class, not one per formatted value: the service
        // memoises the operator's chosen formats (review finding 6).
        private readonly OperatorDateTimeFormat $dates,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly SendSettlementInstructions $settlementInstructions,
    ) {}

    public function handle(Invoice $invoice): void
    {
        // ADR-0071 point 5: the open placement invoice of an order that
        // awaits a bank transfer is mailed as the transfer confirmation —
        // the "how to pay" block, the GiroCode and this PDF in one mail to
        // the payer — rather than as a bare `commerce.invoice-issued`. Only
        // where that mail could not go (no payer account, no resolvable
        // address) does the Rechnung still reach the billing email below.
        if (! $invoice->isPaid() && $invoice->document_path !== null) {
            $order = Order::withoutBrandScope()
                ->whereKey($invoice->order_id)
                ->where('brand_id', $invoice->brand_id)
                ->first();

            $pending = $order?->pendingDeferredPayment();

            if ($order !== null
                && $pending?->provider === SettlementAccount::PROVIDER_BANK_TRANSFER
                && $this->settlementInstructions->handle($order, SendSettlementInstructions::CONFIRM_BANK_TRANSFER)) {
                return;
            }

            // The payer switched to pay-at-the-entrance before the PDF was
            // sealed (#373): the open Rechnung is no request to pay now, and
            // the on-site confirmation has already gone out. The invoice
            // stays on the order page; no bare `invoice-issued` mail. Where
            // no confirmation could go out (an order without a payer
            // account), the Rechnung still reaches the billing email below.
            if ($pending?->provider === SettlementAccount::PROVIDER_ON_SITE && $order->settlement_confirmation_sent_at !== null) {
                return;
            }
        }

        $party = $invoice->billing_party;

        if ($party->email === null) {
            Log::warning('Invoice has no billing email; skipping invoice mail.', [
                'invoice_id' => $invoice->getKey(),
                'invoice_number' => $invoice->invoice_number,
            ]);

            return;
        }

        if ($invoice->document_path === null) {
            // Guarded by the caller; stated here so a future call site
            // cannot silently mail an invoice without its document.
            Log::warning('Invoice document not yet archived; skipping invoice mail.', [
                'invoice_id' => $invoice->getKey(),
            ]);

            return;
        }

        $this->sendMessage->handle(new SendMessageRequest(
            recipientId: null,
            templateKey: $invoice->isPaid() ? self::TEMPLATE_KEY_PAID : self::TEMPLATE_KEY_OPEN,
            payload: new InvoiceMailData(
                invoiceNumber: $invoice->invoice_number,
                recipientName: $party->displayName(),
                sellerName: $invoice->seller->legalName,
                totalGross: $invoice->total_gross,
                currency: $invoice->currency,
                dueOn: $this->dates->date($invoice->due_on),
                termsDaysHint: (int) $invoice->issued_on->diffInDays($invoice->due_on),
                paid: $invoice->isPaid(),
                paidVia: $invoice->paid_via,
                // The day the payment landed, on the brand's clock (#131/#5): a
                // payment at 23:30 UTC is the next day in Berlin, and the mail
                // and the payer's bank statement should agree about which.
                // `due_on` above is a `date` column — a day, with no clock to
                // convert.
                paidAt: $invoice->paid_at === null
                    ? null
                    : $this->dates->date($invoice->paid_at, $this->brandTimezone->handle($invoice->brand_id)),
            ),
            recipientEmail: $party->email,
            // The mail speaks the language of the document it carries
            // (ADR-0068 §6), frozen at issuance.
            recipientLocale: $invoice->locale,
            brandId: $invoice->brand_id,
            attachments: new DataCollection(AttachmentData::class, [
                new AttachmentData(
                    disk: (string) $invoice->document_disk,
                    path: $invoice->document_path,
                    as: $invoice->invoice_number.'.pdf',
                    mime: 'application/pdf',
                ),
            ]),
        ));
    }
}

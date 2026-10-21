<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\BankTransferInstructionsData;
use Konventix\Commerce\Data\BankTransferMailData;
use Konventix\Commerce\Data\OnSiteMailData;
use Konventix\Commerce\Documents\GiroCodeImage;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Fulfillment\DescribeFulfillment;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\PayerUrls;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Data\AttachmentData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * Tells a payer how to pay an order that waits for them (ADR-0071, spec
 * §5.1/§5.2). Three contractual mails, no topic:
 *
 * - `commerce.order-confirmation-bank-transfer` — on a bank transfer start,
 *   sent from `SendInvoiceMail` once the placement invoice's archive is
 *   sealed (so the PDF rides along), or straight from the listener when the
 *   invoice is held, already existed, or will not exist;
 * - `commerce.payment-reminder` — the same block, sent only when a person
 *   asks (#359's console button; ADR-0071 point 7: never a sweep);
 * - `commerce.order-confirmation-on-site` — the amount and the desk
 *   reference.
 *
 * Attachments: the sealed PDF of the order's **open** invoice where one
 * exists (disk form — the byte-identical archive, ADR-0031; a paid invoice
 * from before an ADR-0057 reversal belongs to the first payment and never
 * rides along), and `girocode.svg`. The GiroCode goes as SVG, not PNG: an
 * inline attachment is logged into a JSON column by `SendMessage::log()`,
 * and PNG bytes are not valid UTF-8.
 *
 * The recipient is the order's payer (ADR-0044 — a deferred start always
 * has one, the pay pages require it); an order without one is logged and
 * skipped. A `SendMessage` refusal (no resolvable address) is caught like
 * `SendOrderConfirmationOnOrderPlaced` catches it: the order stands.
 */
final class SendSettlementInstructions implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public const string TEMPLATE_BANK_TRANSFER = 'commerce.order-confirmation-bank-transfer';

    public const string TEMPLATE_ON_SITE = 'commerce.order-confirmation-on-site';

    public const string TEMPLATE_REMINDER = 'commerce.payment-reminder';

    public const string GIROCODE_ATTACHMENT = 'girocode.svg';

    /** The three contractual mails, as the dispatcher addresses them. */
    public const string CONFIRM_BANK_TRANSFER = 'confirm-bank-transfer';

    public const string REMIND_BANK_TRANSFER = 'remind-bank-transfer';

    public const string CONFIRM_ON_SITE = 'confirm-on-site';

    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly SettlementInstructions $instructions,
        private readonly GiroCodeImage $giroCodes,
        private readonly PayerUrls $urls,
        // One instance per class: the service memoises the operator's formats.
        private readonly OperatorDateTimeFormat $dates,
    ) {}

    /**
     * The only door: `$mail` names one of the three mails. The per-mail
     * methods below are private, so no class outside the dispatcher (or an
     * Action calling `handle()`) can reach a mail around authorisation.
     */
    public function handle(Order $order, string $mail): bool
    {
        return match ($mail) {
            self::CONFIRM_BANK_TRANSFER => $this->confirmBankTransfer($order),
            self::REMIND_BANK_TRANSFER => $this->remindBankTransfer($order),
            self::CONFIRM_ON_SITE => $this->confirmOnSite($order),
            default => throw new InvalidArgumentException("Unknown settlement mail [{$mail}]."),
        };
    }

    private function confirmBankTransfer(Order $order): bool
    {
        // Already told for this start (a redelivered job, a late-sealed
        // archive): nothing more to send, and the caller must not fall back
        // to a bare invoice mail either (#373).
        if ($this->confirmationAlreadySent($order)) {
            return true;
        }

        return $this->markConfirmed($order, $this->sendBankTransfer($order, self::TEMPLATE_BANK_TRANSFER));
    }

    private function remindBankTransfer(Order $order): bool
    {
        return $this->sendBankTransfer($order, self::TEMPLATE_REMINDER);
    }

    private function confirmOnSite(Order $order): bool
    {
        if ($this->confirmationAlreadySent($order)) {
            return true;
        }

        return $this->markConfirmed($order, $this->sendOnSite($order));
    }

    /**
     * The flag lives on the order row: re-read it, because the job may hold
     * an instance from before another worker sent the mail. An invoice
     * issued after the stamp (the address was added later) makes the mail a
     * different one — it names the invoice number and carries the PDF — so
     * that still goes out.
     */
    private function confirmationAlreadySent(Order $order): bool
    {
        $sentAt = Order::withoutBrandScope()->whereKey($order->getKey())->value('settlement_confirmation_sent_at');

        if ($sentAt === null) {
            return false;
        }

        $invoice = $this->instructions->openInvoiceOf($order);

        return $invoice === null || $invoice->created_at === null || ! $invoice->created_at->greaterThan(Carbon::parse($sentAt));
    }

    private function markConfirmed(Order $order, bool $sent): bool
    {
        if ($sent) {
            $stamp = now();
            Order::withoutBrandScope()->whereKey($order->getKey())->update(['settlement_confirmation_sent_at' => $stamp]);
            $order->setAttribute('settlement_confirmation_sent_at', $stamp);
            $order->syncOriginalAttribute('settlement_confirmation_sent_at');
        }

        return $sent;
    }

    private function sendOnSite(Order $order): bool
    {
        $instructions = $this->instructions->onSiteFor($order);

        if ($instructions === null || $order->payer_user_id === null) {
            $this->skipped($order, self::TEMPLATE_ON_SITE);

            return false;
        }

        return $this->send($order, self::TEMPLATE_ON_SITE, new OnSiteMailData(
            orderNumberShort: SettlementInstructions::orderReference($order),
            recipientName: $order->billing_party?->displayName(),
            amount: $instructions->amount,
            currency: $instructions->currency,
            reference: $instructions->reference,
            instructions: $instructions->instructions,
            orderUrl: $this->urls->order($order),
            ordersUrl: $this->urls->orders($order->brand_id),
        ), []);
    }

    private function sendBankTransfer(Order $order, string $templateKey): bool
    {
        $instructions = $this->instructions->bankTransferFor($order);

        if ($instructions === null || $order->payer_user_id === null) {
            $this->skipped($order, $templateKey);

            return false;
        }

        // The same open invoice the reference was built from, so the PDF and
        // the Verwendungszweck can never name two different invoices.
        $invoice = $this->instructions->openInvoiceOf($order);

        if ($invoice?->document_path === null) {
            $invoice = null;
        }

        $attachments = [];

        if ($invoice !== null) {
            $attachments[] = new AttachmentData(
                as: $invoice->invoice_number.'.pdf',
                disk: (string) $invoice->document_disk,
                path: $invoice->document_path,
                mime: 'application/pdf',
            );
        }

        $giroCode = $this->instructions->giroCodeFor($instructions);

        if ($giroCode !== null) {
            $attachments[] = new AttachmentData(
                as: self::GIROCODE_ATTACHMENT,
                content: $this->giroCodes->svg($giroCode),
                mime: 'image/svg+xml',
            );
        }

        return $this->send(
            $order,
            $templateKey,
            $this->bankTransferPayload($order, $instructions, $invoice?->invoice_number, $giroCode !== null),
            $attachments,
        );
    }

    private function bankTransferPayload(
        Order $order,
        BankTransferInstructionsData $instructions,
        ?string $attachedInvoiceNumber,
        bool $giroCodeAttached,
    ): BankTransferMailData {
        // F5b (ADR-0087): where the goods are collected, as it is now.
        $fulfillment = app(DescribeFulfillment::class)->mailFieldsFor($order);

        return new BankTransferMailData(
            orderNumberShort: SettlementInstructions::orderReference($order),
            recipientName: $order->billing_party?->displayName(),
            accountHolder: $instructions->accountHolder,
            iban: $instructions->ibanGrouped,
            bic: $instructions->bic,
            bankName: $instructions->bankName,
            amount: $instructions->amount,
            currency: $instructions->currency,
            // A calendar day (`date` column): no clock to convert.
            dueOn: $order->settlement_due_on === null ? null : $this->dates->date($order->settlement_due_on),
            purpose: $instructions->purpose,
            invoiceNumber: $attachedInvoiceNumber,
            giroCodeAttached: $giroCodeAttached,
            orderUrl: $this->urls->order($order),
            ordersUrl: $this->urls->orders($order->brand_id),
            fulfillmentType: $fulfillment['fulfillmentType'],
            pickupPointName: $fulfillment['pickupPointName'],
            pickupAddress: $fulfillment['pickupAddress'],
            pickupCode: $fulfillment['pickupCode'],
            minimumAge: $fulfillment['minimumAge'],
        );
    }

    /**
     * @param  list<AttachmentData>  $attachments
     */
    private function send(Order $order, string $templateKey, BankTransferMailData|OnSiteMailData $payload, array $attachments): bool
    {
        try {
            $this->sendMessage->handle(new SendMessageRequest(
                recipientId: $order->payer_user_id,
                templateKey: $templateKey,
                payload: $payload,
                brandId: $order->brand_id,
                attachments: $attachments === [] ? null : new DataCollection(AttachmentData::class, $attachments),
            ));
        } catch (RuntimeException $exception) {
            Log::warning('Settlement instructions mail could not be sent.', [
                'order_id' => $order->getKey(),
                'template' => $templateKey,
                'reason' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    private function skipped(Order $order, string $templateKey): void
    {
        Log::info('No settlement instructions mail for this order.', [
            'order_id' => $order->getKey(),
            'template' => $templateKey,
            'has_payer' => $order->payer_user_id !== null,
        ]);
    }
}

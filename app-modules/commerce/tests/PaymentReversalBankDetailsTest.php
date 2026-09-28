<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;

/**
 * ADR-0057 point 3 lists "a bank transfer" among the ways a reversed order
 * is repaid, and ADR-0071 point 6 says the reversal mail reads the bank
 * details from the brand's `bank_transfer` row (#188): named exactly when
 * the brand offers transfer, never otherwise.
 */
function reversalBankEvent(Order $order): PaymentReversed
{
    return new PaymentReversed(
        reversalId: (string) Str::ulid(),
        paymentId: (string) Str::ulid(),
        orderId: $order->id,
        brandId: $order->brand_id,
        settlesType: $order->settles_type,
        settlesId: $order->settles_id,
        kind: 'return',
        amount: '119.00',
        currency: 'EUR',
        settlementMethod: 'mollie',
        settlementAccountId: null,
        providerReference: 'chb_1',
        reasonCode: 'AM04',
        repayDueOn: '2026-10-12',
        reversedAt: now()->toIso8601String(),
    );
}

function reversalBankMessage(): SendMessageData
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => str_starts_with($job->message->templateKey, 'commerce.payment-reversed'))
        ->sole()
        ->message;
}

it('names the brand\'s bank details when it offers transfer, in both reversal templates', function (string $settlesType, string $templateKey): void {
    $brand = $this->withBrand();
    $payer = orderMailsRecipient($brand->id);
    SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->forPayer($payer->id)->create([
        'settles_type' => $settlesType,
        'status' => OrderStatus::PaymentReversed,
        'total_gross' => '119.00',
    ]);
    Queue::fake([SendQueuedMessage::class]);

    event(reversalBankEvent($order));

    $message = reversalBankMessage();
    $payload = $message->payload->toArray();

    expect($message->templateKey)->toBe($templateKey)
        ->and($payload['bankTransfer']['ibanGrouped'])->toBe('DE89 3704 0044 0532 0130 00')
        ->and($payload['bankTransfer']['amount'])->toBe('119.00')
        ->and($payload['bankTransfer']['purpose'])->toBe(strtoupper(substr($order->id, -8)))
        ->and(app(TemplateRenderer::class)->render($message)->body)->toContain('DE89 3704 0044 0532 0130 00');
})->with([
    'registration order' => ['registration', 'commerce.payment-reversed'],
    'cart order' => ['cart', 'commerce.payment-reversed-manual'],
]);

it('names no bank details when the brand does not offer transfer', function (): void {
    $brand = $this->withBrand();
    $payer = orderMailsRecipient($brand->id);
    $order = Order::factory()->forPayer($payer->id)->create(['status' => OrderStatus::PaymentReversed]);
    Queue::fake([SendQueuedMessage::class]);

    event(reversalBankEvent($order));

    $message = reversalBankMessage();

    expect($message->payload->toArray()['bankTransfer'])->toBeNull()
        ->and(app(TemplateRenderer::class)->render($message)->body)->not->toContain('IBAN');
});

it('names the order reference, never the paid invoice of the first payment', function (): void {
    $brand = $this->withBrand();
    $payer = orderMailsRecipient($brand->id);
    SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->forPayer($payer->id)->create([
        'settles_type' => 'registration',
        'status' => OrderStatus::PaymentReversed,
        'total_gross' => '119.00',
    ]);
    // The reversal keeps `paid_at` (RecordPaymentReversal): the invoice
    // belongs to the payment that left, so it is not the repayment's reference.
    $invoice = Invoice::factory()->forOrder($order)->create(['paid_at' => now()->subDays(3), 'paid_provider' => 'mollie']);
    Queue::fake([SendQueuedMessage::class]);

    event(reversalBankEvent($order));

    $message = reversalBankMessage();
    $payload = $message->payload->toArray();
    $body = app(TemplateRenderer::class)->render($message)->body;

    expect($payload['bankTransfer']['purpose'])->toBe(SettlementInstructions::orderReference($order))
        ->and($payload['bankTransfer']['purposeIsInvoiceNumber'])->toBeFalse()
        ->and($body)->toContain(SettlementInstructions::orderReference($order))
        ->and($body)->not->toContain($invoice->invoice_number);
});

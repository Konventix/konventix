<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddBillingAddressToOrder;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\SendInvoiceMail;
use Konventix\Commerce\Actions\SendSettlementInstructions;
use Konventix\Commerce\Data\AddOrderBillingAddressData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Listeners\ConfirmDeferredSettlementOnOrderSettlementDeferred;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Data\AttachmentData;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\BrandDomain;

/**
 * Spec §5.1/§5.2, ADR-0071 point 5: the payer who chose a deferred provider
 * is told, once per start, exactly how to pay — for a transfer the account,
 * amount, deadline, reference (the invoice number) with the invoice PDF and
 * a GiroCode; at the entrance the amount, the desk reference and the
 * brand's note. The reminder is the same block, sent only when someone
 * asks (#359's button). `Queue::fake([SendQueuedMessage::class])` keeps
 * the invoice document job running in-process (.ai/rules/tests.md), so the
 * confirmation that rides on it is really sent. Orders and starts come
 * from the shared `deferredInvoiceOrder()` / `deferredStart()` helpers.
 */

/**
 * @return Collection<int, SendQueuedMessage>
 */
function deferredMailsSent(string $templateKey): Collection
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey)
        ->values();
}

/**
 * @return list<string>
 */
function deferredMailsAttachmentNames(SendQueuedMessage $job): array
{
    return collect($job->message->attachments?->all() ?? [])
        ->map(fn (AttachmentData $attachment): string => $attachment->as)
        ->values()
        ->all();
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
    Storage::fake('invoices');
    Queue::fake([SendQueuedMessage::class]);
});

it('sends one bank transfer confirmation with the invoice PDF, the GiroCode and the invoice number as reference', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = deferredInvoiceOrder(payer: $payer);

    deferredStart('bank_transfer', $account, $order);

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $sent = deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER);

    expect($sent)->toHaveCount(1)
        ->and(deferredMailsSent('commerce.invoice-issued'))->toHaveCount(0);

    $message = $sent->first()->message;
    $payload = $message->payload->toArray();

    expect($message->recipientId)->toBe($payer->id)
        ->and($payload['purpose'])->toBe($invoice->invoice_number)
        ->and($payload['invoiceNumber'])->toBe($invoice->invoice_number)
        ->and($payload['iban'])->toBe('DE89 3704 0044 0532 0130 00')
        ->and($payload['bic'])->toBe('COBADEFFXXX')
        ->and($payload['amount'])->toBe('119.00')
        ->and($payload['dueOn'])->toBe('08.10.2026')
        ->and(deferredMailsAttachmentNames($sent->first()))
        ->toBe([$invoice->invoice_number.'.pdf', SendSettlementInstructions::GIROCODE_ATTACHMENT]);

    $body = app(TemplateRenderer::class)->render($message)->body;

    expect($body)->toContain('DE89 3704 0044 0532 0130 00')
        ->and($body)->toContain($invoice->invoice_number)
        ->and($body)->toContain('119.00');
});

it('confirms a held-invoice transfer at once, with the order reference and no PDF', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder('300.00', $payer);

    deferredStart('bank_transfer', $account, $order);

    $sent = deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER);
    $payload = $sent->sole()->message->payload->toArray();

    expect($payload['purpose'])->toBe(SettlementInstructions::orderReference($order))
        ->and($payload['invoiceNumber'])->toBeNull()
        ->and(deferredMailsAttachmentNames($sent->sole()))->toBe([SendSettlementInstructions::GIROCODE_ATTACHMENT]);
});

it('sends the transfer confirmation with the PDF once an operator adds the missing address', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder('300.00', $payer);
    deferredStart('bank_transfer', $account, $order);
    $this->travel(1)->minutes();

    app(AddBillingAddressToOrder::class)->handle($order->fresh(), new AddOrderBillingAddressData(
        organizationName: null,
        recipientName: 'Erika Musterfrau',
        addressLine: 'Hauptstraße 1',
        postalCode: '10115',
        city: 'Berlin',
        countryCode: 'DE',
        vatId: null,
    ));

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $sent = deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER);

    expect($sent)->toHaveCount(2)
        ->and(deferredMailsSent('commerce.invoice-issued'))->toHaveCount(0)
        ->and($sent->last()->message->payload->toArray()['purpose'])->toBe($invoice->invoice_number)
        ->and(deferredMailsAttachmentNames($sent->last()))
        ->toBe([$invoice->invoice_number.'.pdf', SendSettlementInstructions::GIROCODE_ATTACHMENT]);
});

it('confirms a repayment by transfer without the paid invoice\'s PDF', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    // A sealed archive, so "no PDF" proves the paid invoice is filtered out.
    Storage::disk('invoices')->put('x/2026/OLD.pdf', '%PDF-old');
    Invoice::factory()->forOrder($order)->create([
        'paid_at' => now()->subDays(3),
        'document_path' => 'x/2026/OLD.pdf',
        'document_disk' => 'invoices',
        'document_sha256' => hash('sha256', '%PDF-old'),
    ]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    deferredStart('bank_transfer', $account, $order->fresh());

    $sent = deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER);
    $payload = $sent->sole()->message->payload->toArray();

    expect($payload['invoiceNumber'])->toBeNull()
        ->and($payload['purpose'])->toBe(SettlementInstructions::orderReference($order))
        ->and(deferredMailsAttachmentNames($sent->sole()))->toBe([SendSettlementInstructions::GIROCODE_ATTACHMENT]);
});

it('confirms pay at the entrance with the amount, the desk reference and the brand\'s note, and no invoice', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $door = SettlementAccount::factory()->onSite('Kasse im Foyer, ab 16 Uhr.')->create();
    $order = deferredInvoiceOrder(payer: $payer);

    deferredStart('on_site', $door, $order);

    $message = deferredMailsSent(SendSettlementInstructions::TEMPLATE_ON_SITE)->sole()->message;
    $payload = $message->payload->toArray();

    expect($payload['reference'])->toBe(SettlementInstructions::orderReference($order))
        ->and($payload['amount'])->toBe('119.00')
        ->and($payload['instructions'])->toBe('Kasse im Foyer, ab 16 Uhr.')
        ->and($message->attachments)->toBeNull()
        ->and(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse()
        ->and(app(TemplateRenderer::class)->render($message)->body)->toContain(SettlementInstructions::orderReference($order));
});

it('switches back and forth: one mail per start, and the later transfer mail carries the existing PDF at once', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = deferredInvoiceOrder(payer: $payer);

    deferredStart('bank_transfer', $transfer, $order);
    deferredStart('on_site', $door, $order->fresh());
    deferredStart('bank_transfer', $transfer, $order->fresh());

    $transferMails = deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER);
    $invoice = Invoice::query()->where('order_id', $order->id)->sole();

    expect($transferMails)->toHaveCount(2)
        ->and(deferredMailsSent(SendSettlementInstructions::TEMPLATE_ON_SITE))->toHaveCount(1)
        ->and(deferredMailsSent('commerce.invoice-issued'))->toHaveCount(0)
        ->and($transferMails->last()->message->payload->toArray()['invoiceNumber'])->toBe($invoice->invoice_number)
        ->and(deferredMailsAttachmentNames($transferMails->last()))
        ->toBe([$invoice->invoice_number.'.pdf', SendSettlementInstructions::GIROCODE_ATTACHMENT]);
});

it('sends no bare invoice mail for an open invoice once the payer has switched to the entrance', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = deferredInvoiceOrder(payer: $payer);

    deferredStart('bank_transfer', $transfer, $order);
    deferredStart('on_site', $door, $order->fresh());

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    expect($invoice->isPaid())->toBeFalse()->and($invoice->document_path)->not->toBeNull();

    // The PDF is sealed only now, after the switch (the queue was behind).
    app(SendInvoiceMail::class)->handle($invoice);

    expect(deferredMailsSent('commerce.invoice-issued'))->toHaveCount(0)
        ->and(deferredMailsSent(SendSettlementInstructions::TEMPLATE_ON_SITE))->toHaveCount(1);
});

it('links the order pages on the brand\'s own host, not the application host', function (): void {
    $brand = paidInvoiceBrand();
    BrandDomain::factory()->create(['brand_id' => $brand->id, 'host' => 'tickets.brand-mails.example', 'is_primary' => true]);
    $payer = orderMailsRecipient($brand->id);
    $door = SettlementAccount::factory()->onSite()->create();
    $order = deferredInvoiceOrder(payer: $payer);

    deferredStart('on_site', $door, $order);

    $payload = deferredMailsSent(SendSettlementInstructions::TEMPLATE_ON_SITE)->sole()->message->payload->toArray();
    $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

    expect(parse_url($payload['orderUrl'], PHP_URL_HOST))->toBe('tickets.brand-mails.example')
        ->and(parse_url($payload['ordersUrl'], PHP_URL_HOST))->toBe('tickets.brand-mails.example')
        ->and(parse_url($payload['orderUrl'], PHP_URL_HOST))->not->toBe($appHost)
        ->and($payload['orderUrl'])->toEndWith('/'.$order->id);
});

it('lets the cart confirmation step aside for a deferred start, and only then', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $order = deferredInvoiceOrder(payer: $payer, settlesType: 'cart');

    // `null` is the local development checkout: since D-CHK-04 a hosted PSP
    // (`stripe`) sends no confirmation at placement either.
    foreach (['bank_transfer', 'on_site', 'stripe', 'null'] as $provider) {
        event(new OrderPlaced(
            orderId: $order->id,
            brandId: $brand->id,
            settlesType: 'cart',
            settlesId: (string) Str::ulid(),
            totalNet: '100.00',
            totalGross: '119.00',
            currency: 'EUR',
            placedAt: now()->toIso8601String(),
            settlementProvider: $provider,
        ));
    }

    expect(deferredMailsSent('commerce.order-confirmation'))->toHaveCount(1);
});

it('sends the reminder only for an order that awaits a transfer', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $door = SettlementAccount::factory()->onSite()->create();
    $awaiting = deferredInvoiceOrder(payer: $payer);
    $atTheDoor = deferredInvoiceOrder(payer: $payer);
    deferredStart('bank_transfer', $transfer, $awaiting);
    deferredStart('on_site', $door, $atTheDoor);
    $mails = app(SendSettlementInstructions::class);

    expect($mails->handle($awaiting->fresh(), SendSettlementInstructions::REMIND_BANK_TRANSFER))->toBeTrue()
        ->and($mails->handle($atTheDoor->fresh(), SendSettlementInstructions::REMIND_BANK_TRANSFER))->toBeFalse();

    $reminder = deferredMailsSent(SendSettlementInstructions::TEMPLATE_REMINDER)->sole()->message;
    $invoice = Invoice::query()->where('order_id', $awaiting->id)->sole();

    expect($reminder->payload->toArray()['purpose'])->toBe($invoice->invoice_number)
        ->and(app(TemplateRenderer::class)->render($reminder)->subject)->toContain(SettlementInstructions::orderReference($awaiting));
});

it('sends nothing for an order without a payer account', function (): void {
    paidInvoiceBrand();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'payer_user_id' => null, 'total_gross' => '119.00']);
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $transfer);

    expect(app(SendSettlementInstructions::class)->handle($order, SendSettlementInstructions::CONFIRM_BANK_TRANSFER))->toBeFalse()
        ->and(Queue::pushed(SendQueuedMessage::class))->toHaveCount(0);
});

it('falls back to the ordinary invoice mail when the transfer confirmation cannot go out', function (): void {
    paidInvoiceBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder();

    deferredStart('bank_transfer', $account, $order);

    expect(deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER))->toHaveCount(0)
        ->and(deferredMailsSent('commerce.invoice-issued'))->toHaveCount(1);
});

it('promises no GiroCode where none can be built: a franc transfer carries the PDF only', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    $order->forceFill(['currency' => 'CHF'])->save();

    deferredStart('bank_transfer', $account, $order->fresh());

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $sent = deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER)->sole();
    $body = app(TemplateRenderer::class)->render($sent->message)->body;

    expect(deferredMailsAttachmentNames($sent))->toBe([$invoice->invoice_number.'.pdf'])
        ->and($sent->message->payload->toArray()['giroCodeAttached'])->toBeFalse()
        ->and($body)->not->toContain('girocode.svg')
        ->and($body)->not->toContain('GiroCode');
});

it('sends exactly one transfer confirmation and no plain confirmation for a cart placed through PlaceOrderFromCart', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) $payer->getKey());
    CartLine::factory()->forCart($cart)->registration()->create(['unit_amount_net' => '100.00']);

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $transfer, cartCheckoutReturnUrl(), cartCheckoutBillingParty($payer));

    $order = Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();

    expect(deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER))->toHaveCount(1)
        ->and(deferredMailsSent('commerce.order-confirmation'))->toHaveCount(0)
        ->and($order->pendingDeferredPayment()?->provider)->toBe('bank_transfer');
});

it('keeps showing the snapshot IBAN after the brand edits its bank details, on the page and in the reminder', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    deferredStart('bank_transfer', $transfer, $order);

    // A new account after placement (IBAN-change audit case): the invoice
    // snapshot, not the live row, is the account the payer was told.
    $transfer->forceFill(['details' => [...$transfer->details, 'iban' => 'GB82WEST12345698765432', 'bic' => null, 'account_holder' => 'Somebody Else']])->save();

    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertInertia(fn ($page) => $page
            ->where('order.bankTransfer.iban', 'DE89370400440532013000')
            ->where('order.bankTransfer.accountHolder', 'SXLAN e.V.'));

    app(SendSettlementInstructions::class)->handle($order->fresh(), SendSettlementInstructions::REMIND_BANK_TRANSFER);

    $payload = deferredMailsSent(SendSettlementInstructions::TEMPLATE_REMINDER)->sole()->message->payload->toArray();
    expect($payload['iban'])->toBe('DE89 3704 0044 0532 0130 00')
        ->and($payload['accountHolder'])->toBe('SXLAN e.V.');
});

it('reads the live account while no invoice exists yet (no address on a large gross), and names the order reference', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder('300.00', $payer);
    deferredStart('bank_transfer', $transfer, $order);
    expect(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse();

    $transfer->forceFill(['details' => [...$transfer->details, 'iban' => 'GB82WEST12345698765432']])->save();

    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertInertia(fn ($page) => $page
            ->where('order.bankTransfer.iban', 'GB82WEST12345698765432')
            ->where('order.bankTransfer.purpose', SettlementInstructions::orderReference($order))
            ->where('order.bankTransfer.purposeIsInvoiceNumber', false));
});

it('sends no second how-to-pay mail when the queued job is redelivered after the mail went out', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);

    deferredStart('bank_transfer', $account, $order);
    expect(deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER))->toHaveCount(1)
        ->and($order->fresh()->settlement_confirmation_sent_at)->not->toBeNull();

    $event = new OrderSettlementDeferred(
        orderId: $order->id,
        brandId: $order->brand_id,
        settlesType: $order->settles_type,
        settlesId: $order->settles_id,
        provider: 'bank_transfer',
        settlementAccountId: $account->id,
        dueOn: $order->fresh()->settlement_due_on?->toDateString(),
    );
    $this->travel(1)->minutes();

    app(ConfirmDeferredSettlementOnOrderSettlementDeferred::class)->handle($event);
    app(SendInvoiceMail::class)->handle(Invoice::query()->where('order_id', $order->id)->sole());

    expect(deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER))->toHaveCount(1)
        ->and(deferredMailsSent('commerce.invoice-issued'))->toHaveCount(0);
});

it('retries the confirmation job in a queue worker without any brand context', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    $order = $order->fresh();
    $event = new OrderSettlementDeferred(
        orderId: $order->id,
        brandId: $order->brand_id,
        settlesType: $order->settles_type,
        settlesId: $order->settles_id,
        provider: 'bank_transfer',
        settlementAccountId: $account->id,
        dueOn: null,
    );
    // The start has committed; the first job run died before issuing.
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);

    app(BrandContext::class)->forget();
    expect(app(BrandContext::class)->hasBrand())->toBeFalse();

    app(ConfirmDeferredSettlementOnOrderSettlementDeferred::class)->handle($event);

    expect(Invoice::query()->withoutGlobalScopes()->where('order_id', $order->id)->count())->toBe(1)
        ->and(deferredMailsSent(SendSettlementInstructions::TEMPLATE_BANK_TRANSFER))->toHaveCount(1);
});

it('still mails the invoice for an on-site order whose payer has no account to confirm to', function (): void {
    $brand = paidInvoiceBrand();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = deferredInvoiceOrder(payer: orderMailsRecipient($brand->id));
    $transfer = SettlementAccount::factory()->bankTransfer()->create();

    deferredStart('bank_transfer', $transfer, $order);
    $order->forceFill(['payer_user_id' => null])->save();
    deferredStart('on_site', $door, $order->fresh());

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    app(SendInvoiceMail::class)->handle($invoice);

    expect(deferredMailsSent(SendSettlementInstructions::TEMPLATE_ON_SITE))->toHaveCount(0)
        ->and(deferredMailsSent('commerce.invoice-issued'))->toHaveCount(1);
});

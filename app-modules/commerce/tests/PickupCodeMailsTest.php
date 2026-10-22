<?php

declare(strict_types=1);

use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Data\BankTransferMailData;
use Konventix\Commerce\Data\OrderConfirmationMailData;
use Konventix\Commerce\Data\PaymentReceivedMailData;
use Konventix\Commerce\Data\PickupCodeMailData;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Fulfillment\PickupCodeImage;
use Konventix\Commerce\Fulfillment\PickupMails;
use Konventix\Commerce\Listeners\SendPickupCodeMailOnOrderPaid;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Templates\TemplateRenderer;
use Spatie\LaravelData\Data;

/**
 * F5c (D-COM-22, D-COM-29, D-COM-33, ADR-0087 point 5): the buyer gets the
 * pickup code by mail the moment a pickup order is paid, whichever way — as
 * `commerce.pickup-code`, the code in the text and its QR attached — and
 * every pickup mail names the pickup point, the forfeit note and the
 * photo-ID line for 16/18 goods. The unpaid confirmations promise the code
 * instead of printing one. Local helpers are prefixed `pickupMail*`.
 */
beforeEach(function (): void {
    Storage::fake('invoices');
    Queue::fake([SendQueuedMessage::class]);
});

/** The queued messages of `$templateKey`, oldest first. */
function pickupMailPushed(string $templateKey): array
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey)
        ->map(fn (SendQueuedMessage $job): SendMessageData => $job->message)
        ->values()
        ->all();
}

function pickupMailRender(SendMessageData $message): string
{
    return app(TemplateRenderer::class)->render($message)->body;
}

function pickupMailRenderPayload(string $templateKey, Data $payload, string $locale): string
{
    return app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'payer@example.test',
        recipientLocale: $locale,
        templateKey: $templateKey,
        payload: $payload,
        channel: Channel::Mail->value,
    ))->body;
}

function pickupMailCardPayment(Order $order): void
{
    $payment = Payment::factory()->create([
        'order_id' => $order->getKey(),
        'provider' => 'stripe',
        'amount' => $order->total_gross,
        'currency' => $order->currency,
    ]);

    app(RecordPaymentSuccess::class)->handle($payment);
}

it('sends the code, the point, the forfeit note and the QR the moment a card payment lands', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);
    $order = pickupCodeOrder($brand, $buyer);
    $eventId = $order->event_id;
    EventSchedule::factory()->forEvent($eventId)->create(['name' => 'SX31']);

    expect(pickupMailPushed('commerce.pickup-code'))->toBe([]);

    pickupMailCardPayment($order);

    $order = $order->fresh();
    [$message] = pickupMailPushed('commerce.pickup-code');
    $payload = $message->payload->toArray();
    $body = pickupMailRender($message);

    expect($message->recipientId)->toBe($buyer->getKey())
        ->and($message->topicKey)->toBeNull()
        ->and($payload['pickupCode'])->toBe($order->pickup_code)
        ->and($payload['pickupPointName'])->toBe('Infopoint')
        ->and($payload['eventName'])->toBe('SX31')
        ->and($payload['lines'])->toBe([['label' => 'Club Mate', 'quantity' => 6]])
        ->and($payload['orderUrl'])->toContain('/my/orders/'.$order->getKey())
        ->and($body)->toContain($order->pickup_code)
        ->and($body)->toContain('Infopoint')
        ->and($body)->toContain('SX31')
        // The words every pickup mail shares, in German (D-COM-29).
        ->and($body)->toContain('Was bis zum Ende der Veranstaltung nicht abgeholt ist, verfällt.')
        ->and($body)->toContain('wer den Code zeigt');

    // The QR is a PNG embedded in the body (Gmail and Outlook do not render an
    // SVG attachment), base64 so the delivery log's JSON column keeps it; the
    // typed code is in the text beside it.
    $png = app(PickupCodeImage::class)->png($order->pickup_code);

    expect($message->attachments)->toHaveCount(1)
        ->and($message->attachments[0]->as)->toBe('pickup-code.png')
        ->and($message->attachments[0]->mime)->toBe('image/png')
        ->and($message->attachments[0]->contentId)->toBe(PickupCodeImage::CONTENT_ID)
        ->and($message->attachments[0]->base64)->toBeTrue()
        ->and(base64_decode($message->attachments[0]->content, true))->toBe($png)
        ->and(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and($payload['qrContentId'])->toBe(PickupCodeImage::CONTENT_ID)
        ->and($body)->toContain('src="cid:'.PickupCodeImage::CONTENT_ID.'"')
        ->and(json_encode($message->attachments->toArray()))->toBeString();
});

it('delivers the embedded QR through the real mail pipeline, the code in its text part', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);
    $order = pickupCodeOrder($brand, $buyer);
    pickupMailCardPayment($order);
    $code = $order->fresh()->pickup_code;

    // The queued job renders, wraps the body in the brand's layout and sends
    // through the (array) mailer, exactly as a worker would.
    $job = Queue::pushed(SendQueuedMessage::class)
        ->first(fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.pickup-code');
    app()->call([$job, 'handle']);

    $sent = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    $inline = collect($sent->getAttachments())->first(fn ($part): bool => $part->getFilename() === 'pickup-code.png');

    expect($inline)->not->toBeNull()
        ->and($inline->getBody())->toBe(app(PickupCodeImage::class)->png($code))
        ->and($sent->getHtmlBody())->toContain('cid:'.PickupCodeImage::CONTENT_ID)
        ->and($sent->getHtmlBody())->toContain($code)
        ->and($sent->getTextBody())->toContain($code);
});

it('sends it in English to an English reader, with the photo-ID line for restricted goods', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand, 'en');
    $order = pickupCodeOrder($brand, $buyer, productAttributes: ['age_restriction' => AgeRestriction::From16]);

    pickupMailCardPayment($order);

    [$message] = pickupMailPushed('commerce.pickup-code');
    $body = pickupMailRender($message);

    expect($message->recipientLocale)->toBe('en')
        ->and($body)->toContain('Your pickup code')
        ->and($body)->toContain($order->fresh()->pickup_code)
        ->and($body)->toContain('Goods not collected by the end of the event are forfeited.')
        ->and($body)->toContain('aged 16 or over')
        ->and($body)->toContain('photo ID');
});

it('says nothing about an ID where no product is restricted', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);

    pickupMailCardPayment(pickupCodeOrder($brand, $buyer));

    $body = pickupMailRender(pickupMailPushed('commerce.pickup-code')[0]);

    expect($body)->not->toContain('Ausweis');
});

it('names the operator\'s address and no forfeiture for pickup at the organiser', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);
    $order = pickupCodeOrder($brand, $buyer, type: FulfillmentType::Pickup);

    pickupMailCardPayment($order);

    [$message] = pickupMailPushed('commerce.pickup-code');
    $body = pickupMailRender($message);

    expect($message->payload->toArray()['pickupAddress'])->toBe('SXLAN e.V., Hauptstraße 1, 24937 Flensburg')
        ->and($body)->toContain('Abholung beim Veranstalter')
        ->and($body)->toContain('Hauptstraße 1')
        ->and($body)->toContain($order->fresh()->pickup_code)
        // The forfeiture is after the event (D-COM-29); there is none here.
        ->and($body)->not->toContain('verfällt');
});

it('sends no code mail for an order with nothing to collect', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);

    pickupMailCardPayment(pickupCodeOrder($brand, $buyer, type: FulfillmentType::None));

    expect(pickupMailPushed('commerce.pickup-code'))->toBe([]);
});

it('sends it once, even when the order is paid again after a reversal', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);
    $order = pickupCodeOrder($brand, $buyer);

    pickupMailCardPayment($order);
    $order->fresh()->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    pickupMailCardPayment($order->fresh());

    expect(pickupMailPushed('commerce.pickup-code'))->toHaveCount(1)
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('skips a payer it cannot write to without failing the payment', function (): void {
    $brand = fulfillmentBrand();
    // No Messaging recipient: SendMessage has no address to resolve.
    $order = pickupCodeOrder($brand, User::factory()->create());

    pickupMailCardPayment($order);

    expect($order->fresh()->pickup_code)->not->toBeNull()
        ->and(pickupMailPushed('commerce.pickup-code'))->toBe([]);
});

it('promises the code in the unpaid bank-transfer confirmation and prints it in the payment-received mail', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);
    $order = pickupCodeOrder($brand, $buyer, productAttributes: ['age_restriction' => AgeRestriction::From18]);
    $account = SettlementAccount::factory()->bankTransfer()->create();

    deferredStart('bank_transfer', $account, $order);

    [$unpaid] = pickupMailPushed('commerce.order-confirmation-bank-transfer');
    $unpaidBody = pickupMailRender($unpaid);

    expect($unpaid->payload->toArray()['pickupCode'])->toBeNull()
        ->and($unpaid->payload->toArray()['pickupPointName'])->toBe('Infopoint')
        ->and($unpaidBody)->toContain('Deinen Abholcode bekommst du in einer eigenen Mail, sobald deine Bestellung bezahlt ist.')
        ->and($unpaidBody)->toContain('Infopoint')
        ->and($unpaidBody)->toContain('ab 18 Jahren')
        ->and($unpaidBody)->not->toContain('Dein Abholcode:');

    // The invoice issued at placement is open; the booking comes later.
    $this->travelTo(now()->addDays(2));
    app(SettlementAdapterRegistry::class)->forProvider('bank_transfer')
        ->markOrderPaid($account->id, $order->fresh(), (string) $order->total_gross, 'EUR', 'bank_transfer');

    $code = $order->fresh()->pickup_code;
    [$received] = pickupMailPushed('commerce.payment-received');
    $receivedBody = pickupMailRender($received);

    expect($received->payload->toArray()['pickupCode'])->toBe($code)
        ->and($received->payload->toArray()['pickupPointName'])->toBe('Infopoint')
        ->and($receivedBody)->toContain('Dein Abholcode: <strong>'.$code.'</strong>')
        ->and($receivedBody)->toContain('Infopoint')
        ->and($receivedBody)->toContain('verfällt')
        ->and($receivedBody)->toContain('ab 18 Jahren')
        ->and(pickupMailPushed('commerce.pickup-code'))->toHaveCount(1);
});

it('confirms a free pickup order and sends its code in the mail of its own', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand);

    pickupCodeOrder($brand, $buyer, productAttributes: ['unit_amount_net' => '0.00']);

    $order = Order::query()->where('payer_user_id', $buyer->getKey())->sole();
    [$confirmation] = pickupMailPushed('commerce.order-confirmation');
    [$code] = pickupMailPushed('commerce.pickup-code');

    // The confirmation is queued with the placement, the payment settles a
    // moment later: it names the point and either prints the code or points
    // to the mail that carries it — which always follows.
    expect($order->status->value)->toBe('paid')
        ->and($order->pickup_code)->not->toBeNull()
        ->and($confirmation->payload->toArray()['pickupPointName'])->toBe('Infopoint')
        ->and(pickupMailRender($confirmation))->toContain('Infopoint')
        ->and($code->payload->toArray()['pickupCode'])->toBe($order->pickup_code)
        ->and(pickupMailPushed('commerce.pickup-code'))->toHaveCount(1);
});

it('prints the code in a confirmation that is built once the order is paid', function (): void {
    $payload = new OrderConfirmationMailData(
        orderNumberShort: 'ABCD1234', recipientName: 'Erika', placedAt: '20.11.2026 10:00',
        lines: [['label' => 'Club Mate', 'quantity' => 6, 'lineGross' => '14.28']], totalGross: '14.28', currency: 'EUR',
        paid: true, reservationUntil: null, ordersUrl: 'https://b.test/my/orders', orderUrl: 'https://b.test/my/orders/1',
        fulfillmentType: 'pickup_at_event', pickupPointName: 'Infopoint', pickupCode: 'K7QM-4XWD',
    );

    expect(pickupMailRenderPayload('commerce.order-confirmation', $payload, 'de'))->toContain('Dein Abholcode: <strong>K7QM-4XWD</strong>')
        ->and(pickupMailRenderPayload('commerce.order-confirmation', $payload, 'en'))->toContain('Your pickup code: <strong>K7QM-4XWD</strong>');
});

it('registers the pickup templates with a sample that renders in both languages', function (string $key): void {
    $template = app(TemplateRegistry::class)->get($key);

    expect($template)->not->toBeNull();

    foreach (['de', 'en'] as $locale) {
        $rendered = app(TemplateRenderer::class)->renderString($template->subjectFor($locale), $template->bodyFor($locale), $locale, $template->sample);
        $body = $rendered->body;

        expect($body)->toContain('K7QM-4XWD')->and($body)->toContain('Infopoint');
    }
})->with(['commerce.pickup-code', 'commerce.pickup-reminder']);

it('renders the shared pickup passage in all five mails in both languages', function (): void {
    $fields = ['fulfillmentType' => 'pickup_at_event', 'pickupPointName' => 'Infopoint', 'pickupAddress' => null, 'pickupCode' => 'K7QM-4XWD', 'minimumAge' => 16];
    $payloads = [
        'commerce.order-confirmation' => new OrderConfirmationMailData(
            ...$fields,
            orderNumberShort: 'ABCD1234', recipientName: 'Erika', placedAt: '20.11.2026 10:00',
            lines: [['label' => 'Club Mate', 'quantity' => 6, 'lineGross' => '14.28']], totalGross: '14.28', currency: 'EUR',
            paid: true, reservationUntil: null, ordersUrl: 'https://b.test/my/orders', orderUrl: 'https://b.test/my/orders/1',
        ),
        'commerce.payment-received' => new PaymentReceivedMailData(
            ...$fields,
            orderNumberShort: 'ABCD1234', recipientName: 'Erika', amount: '14.28', currency: 'EUR', receivedOn: '20.11.2026',
            paidVia: 'Stripe', invoiceNumber: null, orderUrl: 'https://b.test/my/orders/1', ordersUrl: 'https://b.test/my/orders',
        ),
        'commerce.order-confirmation-bank-transfer' => new BankTransferMailData(
            ...$fields,
            orderNumberShort: 'ABCD1234', recipientName: 'Erika', accountHolder: 'SXLAN e.V.', iban: 'DE89370400440532013000', bic: null,
            bankName: 'Bank', amount: '14.28', currency: 'EUR', dueOn: null, purpose: 'ABCD1234', invoiceNumber: null, giroCodeAttached: false,
            orderUrl: 'https://b.test/my/orders/1', ordersUrl: 'https://b.test/my/orders',
        ),
        'commerce.pickup-code' => new PickupCodeMailData(
            ...$fields,
            orderNumberShort: 'ABCD1234', recipientName: 'Erika', lines: [['label' => 'Club Mate', 'quantity' => 6]], eventName: 'SX31',
            eventStartsAt: '20.11.2026 16:00 CET', orderUrl: 'https://b.test/my/orders/1', ordersUrl: 'https://b.test/my/orders',
        ),
    ];

    foreach ($payloads as $key => $payload) {
        $de = pickupMailRenderPayload($key, $payload, 'de');
        $en = pickupMailRenderPayload($key, $payload, 'en');

        // Bank transfer is unpaid by nature; it still prints a code if it has one.
        expect($de)->toContain('Infopoint')->toContain('K7QM-4XWD')->toContain('ab 16 Jahren')->toContain('verfällt')
            ->and($en)->toContain('Infopoint')->toContain('K7QM-4XWD')->toContain('aged 16 or over')->toContain('forfeited');
    }
});

it('queues a job for a paid pickup order only, after the commit', function (): void {
    Queue::fake();
    $brand = fulfillmentBrand();
    $isCodeJob = fn (CallQueuedListener $job): bool => $job->class === SendPickupCodeMailOnOrderPaid::class;

    // Every ticket order passes through OrderPaid: it must not cost a job.
    pickupMailCardPayment(pickupCodeOrder($brand, pickupCodeBuyer($brand), type: FulfillmentType::None));
    Queue::assertNotPushed(CallQueuedListener::class, $isCodeJob);

    pickupMailCardPayment(pickupCodeOrder($brand, pickupCodeBuyer($brand)));
    Queue::assertPushed(CallQueuedListener::class, $isCodeJob);

    expect((new SendPickupCodeMailOnOrderPaid(app(PickupMails::class)))->afterCommit)->toBeTrue();
});

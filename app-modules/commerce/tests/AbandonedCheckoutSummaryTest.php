<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\HostedPaymentState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Notices\AbandonedCheckoutSummary;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\Brand;

/**
 * D-NTF-08 (ADR-0095 point 7, #649 AP5): an abandoned checkout is no page of
 * its own. Each order the checkout-grace sweep ends as abandoned is one entry
 * of `commerce.checkout-abandoned`, and at 08:00 in the brand's zone stage 1
 * of that type's chain gets one summary: how many, how much, and the buyers
 * who abandoned repeatedly and bought nothing since.
 *
 * The production patterns of 2026-10-14 … 2026-11-02 (#649): one session
 * (VGZMSEGS), four sessions in nine minutes (F92AZ4B3), an abandon followed by
 * a purchase two minutes later (9R1RC1KP), and the F92AZ4B3 buyer abandoning
 * a second time without buying (SCKQBH5G).
 *
 * Helpers are prefixed `abandonedSummary*` (Pest helpers are process-global).
 */
final class AbandonedSummaryTestAdapter implements ProvidesHostedCheckout, SettlementAdapter
{
    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        return null;
    }

    public function startCheckout(SettlementAccount $account, Order $order, string $returnUrl): CheckoutRedirect
    {
        return new CheckoutRedirect(paymentId: 'unused', url: 'https://checkout.test/unused');
    }

    public function hostedPaymentState(Payment $payment): HostedPaymentState
    {
        return HostedPaymentState::NotPaid;
    }

    public function defaultCheckoutLabel(): string
    {
        return 'Test checkout';
    }
}

function abandonedSummaryBuyer(Brand $brand, string $name): User
{
    $user = orderMailsRecipient($brand->id);
    $user->forceFill(['name' => $name])->save();
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $user->getKey()]);

    return $user;
}

/**
 * A cart checkout `$buyer` started at `$startedAt` and gave up on after
 * `$attempts` hosted sessions three minutes apart — every one but the last
 * superseded by the next, the last run out at Stripe — left for the sweep
 * an hour after the last session.
 */
function abandonedSummaryCheckout(User $buyer, CarbonImmutable $startedAt, int $attempts, string $gross = '59.50'): Order
{
    app(SettlementAdapterRegistry::class)->register(SettlementAccount::PROVIDER_STRIPE, AbandonedSummaryTestAdapter::class);

    $cart = Cart::factory()->create(['payer_user_id' => $buyer->id]);
    $line = CartLine::factory()->forCart($cart)->registration()->create();

    $order = Order::factory()->create([
        'settles_type' => 'cart',
        'settles_id' => $cart->id,
        'request_key' => $cart->id,
        'payer_user_id' => $buyer->id,
        'status' => OrderStatus::Pending,
        'total_gross' => $gross,
        'currency' => 'EUR',
        'created_at' => $startedAt,
    ]);
    OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'settles_kind' => 'registration',
        'settles_ref' => $line->ref_id,
    ]);

    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        $last = $attempt === $attempts;

        Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => SettlementAccount::PROVIDER_STRIPE,
            'amount' => $gross,
            'currency' => 'EUR',
            'status' => $last ? PaymentStatus::Expired : PaymentStatus::Superseded,
            'failure_reason' => $last ? 'checkout_expired' : 'superseded',
            'failed_at' => $startedAt->addMinutes(3 * $attempt),
            'created_at' => $startedAt->addMinutes(3 * ($attempt - 1)),
        ]);
    }

    $cart->forceFill([
        'status' => CartStatus::CheckedOut,
        'checked_out_order_id' => $order->id,
        'expires_at' => $startedAt->addMinutes(3 * $attempts + 60),
    ])->save();

    return $order;
}

/**
 * A cart order `$buyer` paid at `$paidAt`.
 */
function abandonedSummaryPurchase(User $buyer, CarbonImmutable $paidAt): Order
{
    return Order::factory()->paid()->create([
        'settles_type' => 'cart',
        'payer_user_id' => $buyer->id,
        'total_gross' => '59.50',
        'currency' => 'EUR',
        'created_at' => $paidAt->subMinute(),
        'paid_at' => $paidAt,
    ]);
}

/**
 * The summary envelopes queued so far, under `Queue::fake()`.
 *
 * @return Collection<int, SendQueuedMessage>
 */
function abandonedSummaryMessages(?Channel $channel = null): Collection
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === AbandonedCheckoutSummary::TEMPLATE
            && ($channel === null || $job->message->channel === $channel->value),
    )->values();
}

it('tells nobody about the four production patterns when they happen, and stage 1 once the next morning, naming exactly the one repeated buyer', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 18:00:00', 'UTC'));
    $brand = $this->withBrand();
    $admin = commerceNoticeAdmin($brand->id, 'de');
    $manager = commerceNoticeBrandHolder($brand->id, ['commerce.manage-products'], 'Summary Shop Manager');
    $vgz = abandonedSummaryBuyer($brand, 'Vera Einmal');
    $f92 = abandonedSummaryBuyer($brand, 'Frank Wiederholt');
    $r1r = abandonedSummaryBuyer($brand, 'Rita Kauft');
    Queue::fake()->except(CallQueuedListener::class);

    // VGZMSEGS: one session.
    abandonedSummaryCheckout($vgz, CarbonImmutable::parse('2026-11-01 18:00:00', 'UTC'), 1);
    // 9R1RC1KP: one session, then a new order paid two minutes later.
    abandonedSummaryCheckout($r1r, CarbonImmutable::parse('2026-11-01 19:00:00', 'UTC'), 1);
    abandonedSummaryPurchase($r1r, CarbonImmutable::parse('2026-11-01 19:05:00', 'UTC'));
    // F92AZ4B3: four sessions in nine minutes; SCKQBH5G: the same buyer again.
    abandonedSummaryCheckout($f92, CarbonImmutable::parse('2026-11-01 22:31:00', 'UTC'), 4);
    abandonedSummaryCheckout($f92, CarbonImmutable::parse('2026-11-02 00:15:00', 'UTC'), 1);

    $this->travelTo(CarbonImmutable::parse('2026-11-02 02:00:00', 'UTC'));
    expect(app(ExpireCarts::class)->handle())->toBe(4);

    $notices = commerceRaisedNotices('commerce.checkout-abandoned');

    // One entry per abandoned order, recorded for the summary, sent to nobody.
    expect(Order::withoutBrandScope()->where('status', OrderStatus::Abandoned)->count())->toBe(4)
        ->and($notices)->toHaveCount(4)
        ->and($notices->every(fn ($notice): bool => $notice->delivery_mode === NoticeDelivery::DailySummary && $notice->stage_reached === 0))->toBeTrue()
        ->and(commerceRaisedNotices())->toHaveCount(4)
        ->and(Queue::pushed(SendQueuedMessage::class))->toHaveCount(0);

    // Not before 08:00 in the brand's zone.
    $this->travelTo(CarbonImmutable::parse('2026-11-02 07:59:00', 'UTC'));
    $this->artisan('messaging:send-notice-summaries')->assertSuccessful();

    expect(abandonedSummaryMessages())->toHaveCount(0);

    $this->travelTo(CarbonImmutable::parse('2026-11-02 08:05:00', 'UTC'));
    $this->artisan('messaging:send-notice-summaries')->assertSuccessful();

    $mail = abandonedSummaryMessages(Channel::Mail)->sole()->message;
    $payload = $mail->payload->toArray();

    expect(abandonedSummaryMessages()->pluck('message.recipientId')->unique()->values()->all())->toBe([$admin->id])
        ->and(abandonedSummaryMessages()->pluck('message.recipientId')->all())->not->toContain($manager->id)
        ->and($mail->recipientLocale)->toBe('de')
        ->and($payload['count'])->toBe(4)
        ->and($payload['repeatedBuyers'])->toBe([
            ['name' => 'Frank Wiederholt', 'checkouts' => 2, 'attempts' => 5],
        ])
        ->and($payload['url'])->toEndWith('/admin/orders?view=abandoned');

    $body = app(TemplateRenderer::class)->render($mail)->body;

    expect($body)->toContain('Hallo,')
        ->and($body)->toContain('4 Checkouts abgebrochen, zusammen 238,00')
        ->and($body)->toContain('Frank Wiederholt: 2 abgebrochene Checkouts, 5 Zahlversuche')
        ->and($body)->toContain('Abgebrochene Checkouts in der Konsole ansehen')
        ->and($body)->toContain('/admin/orders?view=abandoned')
        ->and($body)->not->toContain('Rita Kauft')
        ->and($body)->not->toContain('Vera Einmal');

    // Reported once: the next run finds nothing left.
    $this->travelTo(CarbonImmutable::parse('2026-11-02 09:05:00', 'UTC'));
    $this->artisan('messaging:send-notice-summaries')->assertSuccessful();

    expect(abandonedSummaryMessages(Channel::Mail))->toHaveCount(1);
});

it('names a buyer for two abandons or three attempts, unless they bought after the first of those checkouts', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 10:00:00', 'UTC'));
    $brand = $this->withBrand();
    commerceNoticeAdmin($brand->id);
    $boughtAfter = abandonedSummaryBuyer($brand, 'Anna Danach');
    $boughtBefore = abandonedSummaryBuyer($brand, 'Bert Vorher');
    $threeTries = abandonedSummaryBuyer($brand, 'Carla Dreimal');
    $twoTries = abandonedSummaryBuyer($brand, 'Dirk Zweimal');
    Queue::fake()->except(CallQueuedListener::class);

    abandonedSummaryCheckout($boughtAfter, CarbonImmutable::parse('2026-11-02 10:00:00', 'UTC'), 1);
    abandonedSummaryCheckout($boughtAfter, CarbonImmutable::parse('2026-11-02 10:30:00', 'UTC'), 1);
    abandonedSummaryPurchase($boughtAfter, CarbonImmutable::parse('2026-11-02 13:00:00', 'UTC'));

    abandonedSummaryPurchase($boughtBefore, CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'));
    abandonedSummaryCheckout($boughtBefore, CarbonImmutable::parse('2026-11-02 11:00:00', 'UTC'), 1);
    abandonedSummaryCheckout($boughtBefore, CarbonImmutable::parse('2026-11-02 11:30:00', 'UTC'), 1);

    abandonedSummaryCheckout($threeTries, CarbonImmutable::parse('2026-11-02 12:00:00', 'UTC'), 3);
    abandonedSummaryCheckout($twoTries, CarbonImmutable::parse('2026-11-02 12:30:00', 'UTC'), 2);

    $this->travelTo(CarbonImmutable::parse('2026-11-02 16:00:00', 'UTC'));
    expect(app(ExpireCarts::class)->handle())->toBe(6);

    $this->travelTo(CarbonImmutable::parse('2026-11-03 08:00:00', 'UTC'));
    $this->artisan('messaging:send-notice-summaries')->assertSuccessful();

    $payload = abandonedSummaryMessages(Channel::Mail)->sole()->message->payload->toArray();

    expect($payload['count'])->toBe(6)
        ->and($payload['repeatedBuyers'])->toBe([
            ['name' => 'Bert Vorher', 'checkouts' => 2, 'attempts' => 2],
            ['name' => 'Carla Dreimal', 'checkouts' => 1, 'attempts' => 3],
        ]);
});

it('raises one entry per abandoned order and none for any other cancellation', function (): void {
    $brand = $this->withBrand();
    commerceNoticeAdmin($brand->id);
    $buyer = abandonedSummaryBuyer($brand, 'Eva Einzeln');
    Queue::fake()->except(CallQueuedListener::class);

    $abandoned = abandonedSummaryCheckout($buyer, CarbonImmutable::now()->subHours(3), 2, '42.00');
    $cancelled = Order::factory()->create(['settles_type' => 'cart', 'payer_user_id' => $buyer->id, 'status' => OrderStatus::Cancelled]);
    $cancel = fn (Order $order, string $reason): OrderCancelled => new OrderCancelled(
        orderId: $order->id,
        brandId: $order->brand_id,
        settlesType: 'cart',
        settlesId: $order->settles_id,
        cancelledByUserId: null,
        reasonCode: $reason,
        creditNoteId: null,
        cancelledAt: now()->toIso8601String(),
    );

    // A replayed event stays one entry.
    event($cancel($abandoned, AbandonedCheckouts::REASON));
    event($cancel($abandoned, AbandonedCheckouts::REASON));
    event($cancel($cancelled, 'payment_window_expired'));

    $notice = commerceRaisedNotices()->sole();

    expect($notice->notice_type)->toBe('commerce.checkout-abandoned')
        ->and($notice->subject_type)->toBe('commerce.order')
        ->and($notice->subject_id)->toBe($abandoned->id)
        ->and($notice->dedupe_key)->toBe('checkout-abandoned:'.$abandoned->id)
        ->and($notice->payload['kind'])->toBe('checkout-abandoned')
        ->and($notice->payload['amount'])->toBe('42.00')
        ->and($notice->payload['attempts'])->toBe(2)
        ->and($notice->payload['payerUserId'])->toBe($buyer->id)
        ->and($notice->payload['url'])->toEndWith('/admin/orders/'.$abandoned->id)
        ->and(Queue::pushed(SendQueuedMessage::class))->toHaveCount(0);
});

it('speaks each recipient\'s own language, with the total formatted for it', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 10:00:00', 'UTC'));
    $brand = $this->withBrand();
    $german = commerceNoticeAdmin($brand->id, 'de');
    $english = commerceNoticeAdmin($brand->id, 'en');
    $buyer = abandonedSummaryBuyer($brand, 'Gerda Zweifach');
    Queue::fake()->except(CallQueuedListener::class);

    abandonedSummaryCheckout($buyer, CarbonImmutable::parse('2026-11-02 10:00:00', 'UTC'), 1, '1234.50');
    abandonedSummaryCheckout($buyer, CarbonImmutable::parse('2026-11-02 11:00:00', 'UTC'), 1, '10.00');

    $this->travelTo(CarbonImmutable::parse('2026-11-02 15:00:00', 'UTC'));
    app(ExpireCarts::class)->handle();

    $this->travelTo(CarbonImmutable::parse('2026-11-03 08:00:00', 'UTC'));
    $this->artisan('messaging:send-notice-summaries')->assertSuccessful();

    $mails = abandonedSummaryMessages(Channel::Mail)->keyBy('message.recipientId');
    $renderer = app(TemplateRenderer::class);

    $toGerman = $mails[$german->id]->message;
    $toEnglish = $mails[$english->id]->message;
    $germanMail = $renderer->render($toGerman);
    $englishMail = $renderer->render($toEnglish);

    expect($toGerman->recipientLocale)->toBe('de')
        ->and($germanMail->subject)->toBe('Abgebrochene Checkouts: 2 seit der letzten Zusammenfassung')
        ->and($germanMail->body)->toContain('2 Checkouts abgebrochen, zusammen 1.244,50')
        ->and($germanMail->body)->toContain('Gerda Zweifach: 2 abgebrochene Checkouts, 2 Zahlversuche')
        ->and($toEnglish->recipientLocale)->toBe('en')
        ->and($englishMail->subject)->toBe('Abandoned checkouts: 2 since the last summary')
        ->and($englishMail->body)->toContain('2 checkouts were abandoned, worth €1,244.50 together')
        ->and($englishMail->body)->toContain('Gerda Zweifach: 2 abandoned checkouts, 2 payment attempts');
});

<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\RecordPaymentReversal;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\ReversalKind;
use Konventix\Commerce\Enums\ReversalStatus;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Events\PaymentReversalRecorded;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Events\StockExhausted;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Listeners\RefundUnitsOnRegistrationQuantityReduced;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Notices\CommerceNoticeSubject;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\RegistrationQuantityReduced;

/**
 * D-NTF-06, D-NTF-09 (ADR-0095, #649 AP5): every Commerce operations notice
 * is one notice on Messaging's chains. Each former fan-out site raises
 * exactly one notice of its own type, a repeat with the same dedupe key
 * raises nothing more, stage 1 (the operator's console admins) hears at once
 * and the brand's shop managers only after 240 minutes without an
 * acknowledgement — and no Commerce code loops over role holders any more.
 *
 * Helpers are prefixed `commerceChains*` (Pest helpers are process-global);
 * the shared ones (`commerceNoticeAdmin()` & co.) live in `Helpers.php`.
 */
/**
 * A provider that refuses every refund.
 */
final class CommerceChainsRefusingAdapter implements SettlementAdapter
{
    /** 'refused': the provider says no; 'silent': the answer is lost and the refund may have happened (#744). */
    public static string $mode = 'refused';

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        throw self::$mode === 'silent'
            ? RefundOutcomeUnclearException::providerSilent('chain-refuse', new RuntimeException('cURL error 28'))
            : ProviderRefusedRefundException::refused('chain-refuse', 'provider refused the refund');
    }
}

beforeEach(function (): void {
    // By day in the brand's zone (UTC without mail settings): stage 2's night
    // pause (22:00-08:00) does not move it.
    $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00:00', 'UTC'));
});

/**
 * The operator's console admin (stage 1) and the brand's shop manager
 * (stage 2), both with recipient rows.
 *
 * @return array{0: string, 1: string}
 */
function commerceChainsPeople(string $brandId): array
{
    $admin = commerceNoticeAdmin($brandId);
    $manager = commerceNoticeBrandHolder($brandId, ['commerce.manage-products'], 'Chain Shop Manager');

    return [$admin->id, $manager->id];
}

function commerceChainsPaymentFailed(Order $order, ?string $paymentId = null): PaymentFailed
{
    return new PaymentFailed(
        paymentId: $paymentId ?? (string) Str::ulid(),
        orderId: $order->id,
        brandId: $order->brand_id,
        settlementMethod: 'stripe',
        reasonCode: 'async_payment_failed',
        failedAt: now()->toIso8601String(),
    );
}

it('registers one notice type per operations notice kind, on the default chain of D-NTF-06', function (): void {
    $types = app(NoticeTypeRegistry::class);

    foreach (OperationsNoticeKind::cases() as $kind) {
        $type = $types->get('commerce.'.$kind->value);

        expect($type->topicKey)->toBe('commerce.operations')
            ->and($type->templateKey)->toBe('commerce.operations-notice')
            ->and($type->subjectType)->toBe($kind->subjectType())
            ->and($types->subjectClassFor($type->subjectType))->toBe(CommerceNoticeSubject::class)
            ->and($type->defaultDelivery)->toBe($kind === OperationsNoticeKind::CheckoutAbandoned ? NoticeDelivery::DailySummary : NoticeDelivery::Chain)
            ->and($type->defaultChain)->toHaveCount(2);

        [$first, $second] = $type->defaultChain;

        expect($first->operatorAdmins)->toBeTrue()
            ->and($first->delayMinutes)->toBe(0)
            ->and($first->permissions)->toBe([])
            ->and($second->operatorAdmins)->toBeFalse()
            ->and($second->permissions)->toBe(['commerce.manage-products'])
            ->and($second->delayMinutes)->toBe(240)
            ->and($second->pauseAtNight)->toBeTrue()
            ->and($second->brandOnly)->toBeTrue();
    }

    expect($types->get('commerce.checkout-abandoned')->summary)->not->toBeNull()
        ->and($types->get('commerce.payment-failed')->summary)->toBeNull();
});

it('lets the operator admins and the brand shop managers see Commerce notices, and nobody else', function (): void {
    $brand = $this->withBrand();
    [$admin, $manager] = commerceChainsPeople($brand->id);
    commerceNoticeBrandHolder($brand->id, ['commerce.view-orders'], 'Chain Viewer');

    $viewers = app(CommerceNoticeSubject::class)->viewers((string) $brand->operator_id, $brand->id);

    expect($viewers)->toEqualCanonicalizing([$admin, $manager])
        ->and(app(CommerceNoticeSubject::class)->viewers((string) $brand->operator_id, null))->toBe([$admin]);
});

it('raises payment-failed once per order: a second failed attempt pages nobody again', function (): void {
    $brand = $this->withBrand();
    [$admin, $manager] = commerceChainsPeople($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $order = Order::factory()->create(['settles_type' => 'cart', 'payer_user_id' => null]);

    event(commerceChainsPaymentFailed($order));
    event(commerceChainsPaymentFailed($order));

    $notice = commerceRaisedNotices()->sole();

    expect($notice->notice_type)->toBe('commerce.payment-failed')
        ->and($notice->subject_type)->toBe('commerce.order')
        ->and($notice->subject_id)->toBe($order->id)
        ->and($notice->dedupe_key)->toBe('payment-failed:'.$order->id)
        ->and($notice->stage_reached)->toBe(1)
        // Mail and in-app to the one admin, once.
        ->and(Queue::pushed(SendQueuedMessage::class))->toHaveCount(2)
        ->and(commerceNoticeRecipients())->toBe([$admin])
        ->and(commerceNoticeRecipients())->not->toContain($manager);
});

it('reaches the brand shop managers 240 minutes later when nobody acknowledged the notice (D-NTF-06)', function (): void {
    $brand = $this->withBrand();
    [$admin, $manager] = commerceChainsPeople($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $order = Order::factory()->create(['settles_type' => 'cart', 'payer_user_id' => null]);
    event(commerceChainsPaymentFailed($order));

    $this->travelTo(CarbonImmutable::parse('2026-11-03 13:59:00', 'UTC'));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(commerceNoticeRecipients())->toBe([$admin]);

    $this->travelTo(CarbonImmutable::parse('2026-11-03 14:00:00', 'UTC'));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(commerceNoticeRecipients())->toEqualCanonicalizing([$admin, $manager])
        ->and(commerceRaisedNotices()->sole()->stage_reached)->toBe(2);
});

it('keeps a sold-out variant one notice a day', function (): void {
    $brand = $this->withBrand();
    [$admin] = commerceChainsPeople($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $product = Product::factory()->create(['name' => 'Con Cap']);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'label' => null]);
    $soldOut = fn (): StockExhausted => new StockExhausted(
        variantId: $variant->id,
        productId: $product->id,
        brandId: $brand->id,
        exhaustedAt: now()->toIso8601String(),
    );

    event($soldOut());
    $this->travelTo(CarbonImmutable::parse('2026-11-03 16:00:00', 'UTC'));
    event($soldOut());

    expect(commerceRaisedNotices('commerce.stock-exhausted')->pluck('dedupe_key')->all())->toBe(['stock-exhausted:'.$variant->id.':2026-11-03'])
        ->and(commerceRaisedNotices('commerce.stock-exhausted')->sole()->subject_type)->toBe('commerce.product-variant')
        ->and(commerceNoticeRecipients())->toBe([$admin]);

    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00:00', 'UTC'));
    event($soldOut());

    expect(commerceRaisedNotices('commerce.stock-exhausted'))->toHaveCount(2);
});

it('raises dispute-opened and payment-reversed once per reversal, about the payment', function (): void {
    $brand = $this->withBrand();
    [$admin, $manager] = commerceChainsPeople($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => null]);
    $reversalId = (string) Str::ulid();
    $paymentId = (string) Str::ulid();
    $recorded = fn (string $kind, string $status): PaymentReversalRecorded => new PaymentReversalRecorded(
        reversalId: $reversalId,
        paymentId: $paymentId,
        orderId: $order->id,
        brandId: $order->brand_id,
        kind: $kind,
        status: $status,
        amount: '119.00',
        currency: 'EUR',
        provider: 'stripe',
        providerReference: 'dp_chain_1',
        reasonCode: 'fraudulent',
        occurredAt: now()->toIso8601String(),
    );

    // A provider redelivering the opened dispute, then losing it.
    event($recorded('dispute', 'open'));
    event($recorded('dispute', 'open'));
    event($recorded('dispute', 'final'));

    expect(commerceRaisedNotices()->map(fn ($notice): array => [$notice->notice_type, $notice->subject_type, $notice->subject_id, $notice->dedupe_key])->all())->toBe([
        ['commerce.dispute-opened', 'commerce.payment', $paymentId, 'dispute-opened:'.$reversalId],
        ['commerce.payment-reversed', 'commerce.payment', $paymentId, 'payment-reversed:'.$reversalId],
    ])
        ->and(commerceNoticeRecipients())->toBe([$admin])
        ->and(commerceNoticeRecipients())->not->toContain($manager);
});

it('raises payment-unapplied once per payment', function (): void {
    $brand = $this->withBrand();
    [$admin] = commerceChainsPeople($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $order = Order::factory()->create(['settles_type' => 'cart', 'payer_user_id' => null]);
    $paymentId = (string) Str::ulid();
    $unapplied = new PaymentUnapplied(
        paymentId: $paymentId,
        orderId: $order->id,
        brandId: $brand->id,
        amount: '119.00',
        currency: 'EUR',
        provider: 'stripe',
        settlementAccountId: null,
        receivedAt: now()->toIso8601String(),
    );

    event($unapplied);
    event($unapplied);

    $notice = commerceRaisedNotices()->sole();

    expect($notice->notice_type)->toBe('commerce.payment-unapplied')
        ->and($notice->subject_type)->toBe('commerce.payment')
        ->and($notice->dedupe_key)->toBe('payment-unapplied:'.$paymentId)
        ->and(commerceNoticeRecipients())->toBe([$admin]);
});

it('raises unit-refund-failed once per reduction when the refund of the removed units fails', function (string $mode, string $titleStart, string $adviceContains): void {
    CommerceChainsRefusingAdapter::$mode = $mode;
    $brand = $this->withBrand();
    [$admin, $manager] = commerceChainsPeople($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $registrationId = (string) Str::ulid();
    // Paid through a provider that refuses the refund: the reduction stands
    // and the money has to go back by hand.
    $order = Order::factory()->paid()->create([
        'settles_type' => 'registration',
        'settles_id' => $registrationId,
        'request_key' => $registrationId,
        'currency' => 'EUR',
        'total_net' => '30.00',
        'total_tax' => '5.70',
        'total_gross' => '35.70',
    ]);
    OrderLine::factory()->forOrder($order)->create([
        'settles_kind' => 'registration',
        'settles_ref' => $registrationId,
        'quantity' => 3,
        'unit_amount_net' => '10.00',
        'tax_class' => TaxClass::Standard,
        'tax_rate' => '19.00',
        'discount_net' => '0.00',
        'line_net' => '30.00',
        'line_tax' => '5.70',
        'line_gross' => '35.70',
    ]);

    Invoice::factory()->create(['order_id' => $order->id, 'total_net' => '30.00', 'total_tax' => '5.70', 'total_gross' => '35.70']);
    $account = SettlementAccount::factory()->create(['provider' => 'chain-refuse']);
    Payment::factory()->create([
        'order_id' => $order->id,
        'settlement_account_id' => $account->id,
        'provider' => 'chain-refuse',
        'status' => PaymentStatus::Succeeded,
        'amount' => '35.70',
        'currency' => 'EUR',
        'received_at' => now(),
    ]);
    app(SettlementAdapterRegistry::class)->register('chain-refuse', CommerceChainsRefusingAdapter::class);

    $reductionId = (string) Str::ulid();
    $reduced = new RegistrationQuantityReduced(
        registrationId: $registrationId,
        reductionId: $reductionId,
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        registrantUserId: (string) Str::ulid(),
        removedUnits: 1,
        previousQuantity: 3,
        newQuantity: 2,
        removedGrants: [],
        reasonCode: 'registrant-request',
        reducedByUserId: null,
        reducedAt: now()->toIso8601String(),
    );

    app(RefundUnitsOnRegistrationQuantityReduced::class)->handle($reduced);
    app(RefundUnitsOnRegistrationQuantityReduced::class)->handle($reduced);

    $notice = commerceRaisedNotices()->sole();

    expect($notice->notice_type)->toBe('commerce.unit-refund-failed')
        ->and($notice->subject_type)->toBe('commerce.order')
        ->and($notice->subject_id)->toBe($order->id)
        ->and($notice->dedupe_key)->toBe('unit-refund-failed:'.$reductionId)
        ->and(commerceNoticeRecipients())->toBe([$admin])
        ->and(commerceNoticeRecipients())->not->toContain($manager)
        // An unknown outcome (#744) says the opposite of a refusal: look in the dashboard before sending anything.
        ->and($notice->payload['title'])->toStartWith($titleStart)
        ->and($notice->payload['detail'])->toContain($adviceContains);

    // Never retried into a second refund: one attempt, however the supervisor is set.
    expect((new ReflectionProperty(RefundUnitsOnRegistrationQuantityReduced::class, 'tries'))->getDefaultValue())->toBe(1);
})->with([
    'the provider refused' => ['refused', 'Erstattung offen', 'das Geld muss im Dashboard des Anbieters zurückgeschickt werden'],
    'the provider did not answer' => ['silent', 'Erstattung unklar', 'nichts erneut schicken'],
]);

it('raises legacy-payment-reversal once per provider notification, and again when the dispute is decided', function (): void {
    $brand = $this->withBrand();
    [$admin] = commerceChainsPeople($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $order = Order::factory()->legacy('eventula', 'purchase:5150')->create(['settles_type' => 'cart', 'total_gross' => '119.00', 'currency' => 'EUR']);
    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'stripe',
        'external_id' => null,
        'provider_transaction_id' => 'pi_chain_legacy',
        'settlement_account_id' => null,
        'amount' => '119.00',
        'currency' => 'EUR',
        'received_at' => now()->subYear(),
    ]);
    $report = fn (ReversalStatus $status): mixed => app(ActionDispatcher::class)->as(Actor::system('commerce:webhook-stripe'))->dispatch(
        RecordPaymentReversal::class,
        $payment,
        ReversalKind::Dispute,
        $status,
        '119.00',
        'EUR',
        'dp_chain_legacy',
        'fraudulent',
        null,
        now(),
    );

    $report(ReversalStatus::Open);
    $report(ReversalStatus::Open);
    $report(ReversalStatus::Final);

    expect(commerceRaisedNotices('commerce.legacy-payment-reversal')->pluck('dedupe_key')->all())->toBe([
        "legacy-payment-reversal:{$payment->id}:dp_chain_legacy:open",
        "legacy-payment-reversal:{$payment->id}:dp_chain_legacy:final",
    ])
        ->and(commerceRaisedNotices()->pluck('subject_type')->unique()->all())->toBe(['commerce.payment'])
        ->and(commerceNoticeRecipients())->toBe([$admin]);
});

it('hashes a dedupe scope too long for the column instead of refusing the notice', function (): void {
    $key = OperationsNotices::dedupeKey(OperationsNoticeKind::LegacyPaymentReversal, str_repeat('x', 300));

    expect(strlen($key))->toBeLessThanOrEqual(255)
        ->and($key)->toStartWith('legacy-payment-reversal:sha1:')
        ->and(OperationsNotices::dedupeKey(OperationsNoticeKind::PaymentFailed, 'order-1'))->toBe('payment-failed:order-1');
});

it('leaves no loop over role holders anywhere in Commerce (ADR-0095)', function (): void {
    $root = dirname(__DIR__).'/src';
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root) + 1);
        $code = (string) file_get_contents($file->getPathname());

        // The subject answers "who may see it" for Messaging; it sends nothing.
        if ($relative !== 'Notices/CommerceNoticeSubject.php' && (str_contains($code, 'userIdsWithPermission(') || str_contains($code, 'RoleHolders'))) {
            $offenders[] = $relative.' resolves role holders';
        }

        // The template is registered by `Mail/CommerceMessageTemplates` and named by
        // `OperationsNotices`; nobody sends it by hand.
        if (! in_array($relative, ['Mail/CommerceMessageTemplates.php', 'Notices/OperationsNotices.php'], true) && str_contains($code, "'commerce.operations-notice'")) {
            $offenders[] = $relative.' names commerce.operations-notice';
        }
    }

    expect($offenders)->toBe([]);
});

it('sends a chain stage notice in each recipient\'s own language', function (): void {
    $brand = $this->withBrand();
    $german = commerceNoticeAdmin($brand->id, 'de');
    $english = commerceNoticeAdmin($brand->id, 'en');
    Queue::fake()->except(CallQueuedListener::class);

    $order = Order::factory()->create(['settles_type' => 'cart', 'payer_user_id' => null]);
    event(commerceChainsPaymentFailed($order));

    $mails = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.operations-notice' && $job->message->channel === 'mail',
    )->keyBy('message.recipientId');
    $renderer = app(TemplateRenderer::class);

    expect($mails[$german->id]->message->recipientLocale)->toBe('de')
        ->and($renderer->render($mails[$german->id]->message)->body)->toContain('In der Konsole öffnen')
        ->and($renderer->render($mails[$german->id]->message)->body)->toContain('Quittieren: Ich kümmere mich darum')
        ->and($mails[$english->id]->message->recipientLocale)->toBe('en')
        ->and($renderer->render($mails[$english->id]->message)->body)->toContain('Open in the console');
});

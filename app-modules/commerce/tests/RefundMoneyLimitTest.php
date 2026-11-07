<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Data\CreditNoteLineSelectionData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Exceptions\PaymentNoLongerUnappliedException;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Listeners\RefundUnitsOnRegistrationQuantityReduced;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Mollie\MollieApi;
use Konventix\Commerce\Settlement\Mollie\MolliePaymentSnapshot;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Http\Middleware\ResolveApiHost;
use Konventix\Extensibility\Http\Problems\ProblemRenderer;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Money\MoneyActor;
use Konventix\Platform\Money\MoneyLimit;
use Konventix\Platform\Money\MoneyLimitExceeded;
use Konventix\Platform\Money\MoneyMovement;
use Konventix\Platform\Money\MoneyMovementUnclear;
use Konventix\Platform\Money\MoneyReservation;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Mollie\Api\Exceptions\MollieException;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\CreatePaymentRefundRequest;

/**
 * #743: the per-token money limit inside `RefundOrder`. The check sits in the
 * Action, so every caller meets it: a token's call (the ambient actor), the
 * Registration listener (the token the event names) and the console (a person,
 * unaffected). Helpers are prefixed `moneyLimit` (Pest helpers are process-global).
 */
final class MoneyLimitSpyAdapter implements SettlementAdapter
{
    /** @var list<string> */
    public array $refunds = [];

    /** 'refuse' = the provider definitely says no; 'unclear' = a failure that leaves open whether money moved. */
    public ?string $failWith = null;

    /** Runs once while the provider call is "in flight": what a second parallel request does. */
    public ?Closure $during = null;

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        if ($this->failWith === 'refuse') {
            throw ProviderRefusedRefundException::refused('spy', 'no');
        }

        if ($this->failWith === 'unclear') {
            throw new RuntimeException('connection reset');
        }

        $this->refunds[] = $amount;

        if ($this->during !== null) {
            $hook = $this->during;
            $this->during = null;
            $hook();
        }

        return 're_'.count($this->refunds);
    }
}

/** @return array{0: Order, 1: MoneyLimitSpyAdapter} */
function moneyLimitOrder(string $gross = '119.00'): array
{
    $order = Order::factory()->paid()->create([
        'settles_type' => 'registration',
        'settles_id' => (string) Str::ulid(),
        'total_gross' => $gross,
    ]);
    Invoice::factory()->forOrder($order)->create();
    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'spy',
        'settlement_account_id' => (string) Str::ulid(),
        'amount' => $gross,
        'currency' => $order->currency,
    ]);

    app(SettlementAdapterRegistry::class)->register('spy', MoneyLimitSpyAdapter::class);
    $spy = app(MoneyLimitSpyAdapter::class);
    app()->instance(MoneyLimitSpyAdapter::class, $spy);

    return [$order, $spy];
}

function moneyLimitToken(int $limitCents): ApiToken
{
    return ApiToken::factory()->create(['money_limit_cents' => $limitCents]);
}

/** Runs the refund as the token does through the dispatcher: the ambient actor is the token. */
function moneyLimitRefundAs(ApiToken $token, Order $order): Order
{
    return app(ActorContext::class)->runAs(
        Actor::fromPrincipal($token),
        fn (): Order => app(RefundOrder::class)->handle($order, reasonCode: 'customer-request'),
    );
}

it('refuses a token with the default limit 0: nothing moves, nothing is written, the denial is audited', function (): void {
    $this->withBrand();
    [$order, $spy] = moneyLimitOrder();
    $token = moneyLimitToken(0);

    $thrown = null;

    try {
        moneyLimitRefundAs($token, $order);
    } catch (MoneyLimitExceeded $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(MoneyLimitExceeded::class)
        ->and($thrown->getStatusCode())->toBe(403)
        ->and($thrown->problemCode)->toBe('money_limit_exceeded')
        ->and($thrown->status->requestedCents)->toBe(11900)
        ->and($spy->refunds)->toBe([])
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0)
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(0);

    $audit = AuditLogEntry::query()->where('action', 'extensibility.api-token.money-limit-exceeded')->sole();

    expect($audit->subject_id)->toBe($token->id)
        ->and($audit->actor_type)->toBe('api_token')
        ->and($audit->actor_id)->toBe($token->id)
        ->and($audit->context['amount_cents'])->toBe(11900)
        ->and($audit->context['limit_cents'])->toBe(0)
        ->and($audit->context['remaining_cents'])->toBe(0);
});

it('refuses a refund above the limit, and lets one within it through and writes the ledger', function (): void {
    $this->withBrand();
    [$order, $spy] = moneyLimitOrder('119.00');
    $token = moneyLimitToken(10000);

    expect(fn () => moneyLimitRefundAs($token, $order))->toThrow(MoneyLimitExceeded::class);
    expect($spy->refunds)->toBe([])
        ->and(AuditLogEntry::query()->where('action', 'extensibility.api-token.money-limit-exceeded')->sole()->context['remaining_cents'])->toBe(10000);

    $token->forceFill(['money_limit_cents' => 11900])->save();

    $refunded = moneyLimitRefundAs($token, $order);

    $row = ApiTokenMoneyMovement::query()->sole();

    expect($refunded->status)->toBe(OrderStatus::Refunded)
        ->and($spy->refunds)->toBe(['119.00'])
        ->and($row->api_token_id)->toBe($token->id)
        ->and($row->amount_cents)->toBe(11900)
        ->and($row->status)->toBe('confirmed');
});

it('does not charge one token for another and does not limit a person', function (): void {
    $this->withBrand();
    [$first] = moneyLimitOrder('50.00');
    [$second, $spy] = moneyLimitOrder('50.00');
    $rich = moneyLimitToken(5000);
    $poor = moneyLimitToken(0);

    moneyLimitRefundAs($rich, $first);

    // The first token has used all of its limit; that changes nothing for the second.
    expect(fn () => moneyLimitRefundAs($poor, $second))->toThrow(MoneyLimitExceeded::class)
        ->and(ApiTokenMoneyMovement::query()->where('api_token_id', $poor->id)->count())->toBe(0)
        ->and(ApiTokenMoneyMovement::query()->where('api_token_id', $rich->id)->count())->toBe(1);

    // A person in the console meets no limit and leaves no ledger row.
    $person = User::factory()->create();
    app(ActorContext::class)->runAs(Actor::fromPrincipal($person), fn () => app(RefundOrder::class)->handle($second, reasonCode: 'customer-request'));

    expect($spy->refunds)->toBe(['50.00', '50.00'])
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(1);
});

it('counts a window of 24 hours: yesterday\'s refund frees its room', function (): void {
    $this->withBrand();
    [$first] = moneyLimitOrder('60.00');
    [$second] = moneyLimitOrder('60.00');
    $token = moneyLimitToken(7000);

    moneyLimitRefundAs($token, $first);
    expect(fn () => moneyLimitRefundAs($token, $second))->toThrow(MoneyLimitExceeded::class);

    ApiTokenMoneyMovement::query()->update(['created_at' => now()->subHours(25)]);

    expect(moneyLimitRefundAs($token, $second)->status)->toBe(OrderStatus::Refunded);
});

it('gives the room back when the provider definitely refuses, and records nothing', function (): void {
    $this->withBrand();
    [$order, $spy] = moneyLimitOrder('119.00');
    $token = moneyLimitToken(11900);
    $spy->failWith = 'refuse';

    expect(fn () => moneyLimitRefundAs($token, $order))->toThrow(ProviderRefusedRefundException::class);

    expect(ApiTokenMoneyMovement::query()->sole()->status)->toBe('released')
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0);

    // The released room is whole again: the retry goes through.
    $spy->failWith = null;

    expect(moneyLimitRefundAs($token, $order)->status)->toBe(OrderStatus::Refunded)
        ->and(ApiTokenMoneyMovement::query()->sole()->status)->toBe('confirmed');
});

it('keeps the reservation when the outcome is unclear, and refuses the same refund again instead of passing it for free', function (): void {
    $this->withBrand();
    [$order, $spy] = moneyLimitOrder('119.00');
    $token = moneyLimitToken(11900);
    $spy->failWith = 'unclear';

    // Not a refusal (#744): the provider may have paid, and the caller is told so.
    expect(fn () => moneyLimitRefundAs($token, $order))->toThrow(RefundOutcomeUnclearException::class);

    // The money may have gone: the room stays taken.
    expect(ApiTokenMoneyMovement::query()->sole()->status)->toBe('reserved');

    // The same refund again would ask the provider again and (Mollie stamps a new key per request) could pay twice:
    // 409, no provider call, no new row, audited.
    $spy->failWith = null;
    $thrown = null;

    try {
        moneyLimitRefundAs($token, $order);
    } catch (MoneyMovementUnclear $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(MoneyMovementUnclear::class)
        ->and($thrown->getStatusCode())->toBe(409)
        ->and($thrown->problemCode)->toBe('money_movement_unclear')
        ->and($spy->refunds)->toBe([])
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(1)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(AuditLogEntry::query()->where('action', 'extensibility.api-token.money-movement-refused')->sole()->subject_id)->toBe($token->id);
});

it('renders the unclear-movement refusal as a 409 problem', function (): void {
    $request = Request::create('https://api.x.test/v1/y', 'POST');
    $request->attributes->set(ResolveApiHost::ATTRIBUTE, true);

    $response = ProblemRenderer::render(new MoneyMovementUnclear, $request);

    expect($response->getStatusCode())->toBe(409)
        ->and($response->getData(true)['code'])->toBe('money_movement_unclear');
});

it('gives the room back when the unapplied money turns out to be gone before the provider is asked', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Cancelled, 'settles_type' => 'cart', 'total_gross' => '119.00']);
    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'spy',
        'settlement_account_id' => (string) Str::ulid(),
        'amount' => '119.00',
        'currency' => $order->currency,
    ]);
    app(SettlementAdapterRegistry::class)->register('spy', MoneyLimitSpyAdapter::class);
    $spy = app(MoneyLimitSpyAdapter::class);
    app()->instance(MoneyLimitSpyAdapter::class, $spy);
    $token = moneyLimitToken(11900);

    // A concurrent sweep reverses the payment between the unlocked read and the payment lock.
    $real = app(MoneyLimit::class);
    app()->bind(MoneyLimit::class, fn () => new class($real, $payment) implements MoneyLimit
    {
        public function __construct(private MoneyLimit $inner, private Payment $payment) {}

        public function reserve(MoneyMovement $movement): MoneyReservation
        {
            $reservation = $this->inner->reserve($movement);
            Payment::withoutBrandScope()->whereKey($this->payment->id)->update(['status' => PaymentStatus::Reversed]);

            return $reservation;
        }
    });

    expect(fn () => moneyLimitRefundAs($token, $order))->toThrow(PaymentNoLongerUnappliedException::class);

    expect($spy->refunds)->toBe([])
        ->and(ApiTokenMoneyMovement::query()->sole()->status)->toBe('released');
});

it('keeps a refund counted when the record fails after the provider has paid', function (): void {
    $this->withBrand();
    [$order, $spy] = moneyLimitOrder('119.00');
    $token = moneyLimitToken(11900);

    // The record leg fails after the money has gone: no credit-note number can be drawn.
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'credit_notes') && str_starts_with(strtolower($query->sql), 'insert')) {
            throw new RuntimeException('record failed');
        }
    });

    expect(fn () => moneyLimitRefundAs($token, $order))->toThrow(RuntimeException::class);

    expect($spy->refunds)->toBe(['119.00'])
        ->and(ApiTokenMoneyMovement::query()->sole()->status)->toBe('confirmed');
});

it('takes the token row lock before it counts, so two refunds cannot both pass on the last of the limit', function (): void {
    $this->withBrand();
    [$first] = moneyLimitOrder('60.00');
    [$second] = moneyLimitOrder('60.00');
    $token = moneyLimitToken(7000);

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    moneyLimitRefundAs($token, $first);
    $statements = [];

    // The second asks after the first's reservation is committed: it sees it and is refused.
    expect(fn () => moneyLimitRefundAs($token, $second))->toThrow(MoneyLimitExceeded::class);

    $lock = null;
    $sum = null;

    foreach ($statements as $at => $sql) {
        if ($lock === null && str_contains($sql, 'from "api_tokens"') && str_contains($sql, 'for update')) {
            $lock = $at;
        }

        if ($sum === null && str_contains($sql, 'sum(amount_cents)')) {
            $sum = $at;
        }
    }

    expect($lock)->not->toBeNull()
        ->and($sum)->not->toBeNull()
        ->and($lock)->toBeLessThan($sum);
});

it('refuses the same key twice, for a refund and for a reduction, and checks another key against what is left', function (): void {
    $this->withBrand();
    [$order] = moneyLimitOrder('119.00');
    $token = moneyLimitToken(11900);

    // Two asks for one movement: the second finds the first's row.
    $limit = app(MoneyLimit::class);
    $movement = new MoneyMovement(
        actor: MoneyActor::token($token->id),
        cents: 8000,
        currency: 'EUR',
        action: 'commerce.refund',
        subjectType: 'order',
        subjectId: $order->id,
        key: 'same',
    );

    $limit->reserve($movement);

    // A movement keyed by its look does not pass twice for free ...
    expect(fn () => $limit->reserve($movement))->toThrow(MoneyMovementUnclear::class);

    // ... and neither does a reduction: a finished one stops at RefundOrder's replay guard, so one that gets here may have paid.
    $reduction = new MoneyMovement($movement->actor, 1000, 'EUR', 'commerce.refund', 'order', $order->id, 'red:x', standsAlone: true);
    $limit->reserve($reduction);

    expect(fn () => $limit->reserve($reduction))->toThrow(MoneyMovementUnclear::class)
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(2);

    // Another key on another subject is another movement and is checked against what is left.
    $other = new MoneyMovement($movement->actor, 4000, 'EUR', 'commerce.refund', 'order', 'another-order', 'other');

    expect(fn () => $limit->reserve($other))->toThrow(MoneyLimitExceeded::class);
});

it('answers a dry run with the limit verdict, and writes no ledger, no provider call, no state', function (): void {
    $this->withBrand();
    [$order, $spy] = moneyLimitOrder('119.00');
    $allowed = moneyLimitToken(20000);
    $refused = moneyLimitToken(100);
    $context = app(DryRunContext::class);

    $result = $context->run(function () use ($allowed, $order, $context): Order {
        $order = moneyLimitRefundAs($allowed, $order);

        expect($context->notes()['moneyLimit']->allowed)->toBeTrue()
            ->and($context->notes()['moneyLimit']->remainingCents)->toBe(20000);

        return $order;
    });

    expect($result->status)->toBe(OrderStatus::Paid)
        ->and($spy->refunds)->toBe([])
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(0);

    $context->run(function () use ($refused, $order): void {
        expect(fn () => moneyLimitRefundAs($refused, $order))->toThrow(MoneyLimitExceeded::class);
    });

    // A dry-run denial did not happen, so it is not audited.
    expect(AuditLogEntry::query()->where('action', 'extensibility.api-token.money-limit-exceeded')->count())->toBe(0);
});

it('charges the token named by the Registration event when the listener refunds', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->paid()->create([
        'settles_type' => 'registration',
        'settles_id' => $registrationId,
        'total_net' => '57.00',
        'total_tax' => '10.83',
        'total_gross' => '67.83',
    ]);
    OrderLine::factory()->forOrder($order)->create([
        'settles_kind' => 'registration',
        'settles_ref' => $registrationId,
        'quantity' => 3,
        'unit_amount_net' => '19.00',
        'tax_rate' => '19.00',
        'line_net' => '57.00',
        'line_tax' => '10.83',
        'line_gross' => '67.83',
    ]);
    Invoice::factory()->create(['order_id' => $order->id, 'total_net' => '57.00', 'total_tax' => '10.83', 'total_gross' => '67.83']);
    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'spy',
        'settlement_account_id' => (string) Str::ulid(),
        'amount' => '67.83',
        'currency' => $order->currency,
    ]);
    app(SettlementAdapterRegistry::class)->register('spy', MoneyLimitSpyAdapter::class);
    $spy = app(MoneyLimitSpyAdapter::class);
    app()->instance(MoneyLimitSpyAdapter::class, $spy);

    $event = static fn (string $reductionId, ?string $tokenId): RegistrationQuantityReduced => new RegistrationQuantityReduced(
        registrationId: $registrationId,
        reductionId: $reductionId,
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        registrantUserId: (string) Str::ulid(),
        removedUnits: 1,
        previousQuantity: 3,
        newQuantity: 2,
        removedGrants: [],
        reasonCode: 'registrant-request',
        reducedByUserId: null,
        reducedAt: now()->toIso8601String(),
        reducedByTokenId: $tokenId,
    );

    $token = moneyLimitToken(0);

    // The listener runs as the system, yet the token on the event is charged: limit 0 refuses.
    app(RefundUnitsOnRegistrationQuantityReduced::class)->handle($event((string) Str::ulid(), $token->id));

    expect($spy->refunds)->toBe([])
        ->and(AuditLogEntry::query()->where('action', 'extensibility.api-token.money-limit-exceeded')->count())->toBe(1);

    // With room, the same path refunds and charges the token.
    $token->forceFill(['money_limit_cents' => 2261])->save();
    app(RefundUnitsOnRegistrationQuantityReduced::class)->handle($event((string) Str::ulid(), $token->id));

    expect($spy->refunds)->toBe(['22.61'])
        ->and(ApiTokenMoneyMovement::query()->where('api_token_id', $token->id)->sole()->amount_cents)->toBe(2261);

    // No token on the event: the system refunds as before, uncharged.
    app(RefundUnitsOnRegistrationQuantityReduced::class)->handle($event((string) Str::ulid(), null));

    expect($spy->refunds)->toBe(['22.61', '22.61'])
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(1);
});

/** A Mollie whose first refund call is carried out and then the answer is lost, as it happens on the wire. */
final class MoneyLimitMollieLosesAnswer implements MollieApi
{
    /** @var list<string> amounts the provider really refunded */
    public array $refunded = [];

    public bool $loseNext = true;

    public function createPayment(array $params, string $apiKey): MolliePaymentSnapshot
    {
        throw new LogicException('not used');
    }

    public function fetchPayment(string $paymentId, string $apiKey): MolliePaymentSnapshot
    {
        throw new LogicException('not used');
    }

    public function refundPayment(string $paymentId, array $params, string $apiKey): string
    {
        $this->refunded[] = $params['amount']['value'];

        if ($this->loseNext) {
            $this->loseNext = false;

            // What the SDK raises when Mollie answers 408/504 after acting: built by the real client.
            try {
                (new MockMollieClient([CreatePaymentRefundRequest::class => MockResponse::error(408, 'Request Timeout', 'The request timed out.')]))
                    ->paymentRefunds->createForId($paymentId, $params);
            } catch (MollieException $e) {
                throw $e;
            }
        }

        return 're_mollie_'.count($this->refunded);
    }
}

/**
 * A paid order of two lines, 59.50 gross for each unit (quantity 2 per line by default: 119.00 a line).
 *
 * @return array{0: Order, 1: list<OrderLine>}
 */
function moneyLimitTwoLineOrder(string $provider, ?string $accountId = null, int $quantity = 1): array
{
    $order = Order::factory()->paid()->create([
        'settles_type' => 'cart',
        'settles_id' => (string) Str::ulid(),
        'total_net' => (string) number_format(100 * $quantity, 2, '.', ''),
        'total_tax' => (string) number_format(19 * $quantity, 2, '.', ''),
        'total_gross' => (string) number_format(119 * $quantity, 2, '.', ''),
    ]);
    Invoice::factory()->forOrder($order)->create([
        'total_net' => number_format(100 * $quantity, 2, '.', ''),
        'total_tax' => number_format(19 * $quantity, 2, '.', ''),
        'total_gross' => number_format(119 * $quantity, 2, '.', ''),
    ]);
    $lines = [];

    foreach ([1, 2] as $position) {
        $lines[] = OrderLine::factory()->forOrder($order)->create([
            'position' => $position, 'quantity' => $quantity, 'unit_amount_net' => '50.00', 'tax_rate' => '19.00',
            'line_net' => number_format(50 * $quantity, 2, '.', ''), 'line_tax' => number_format(9.5 * $quantity, 2, '.', ''),
            'line_gross' => number_format(59.5 * $quantity, 2, '.', ''), 'discount_net' => '0.00',
        ]);
    }

    Payment::factory()->succeeded()->create([
        'order_id' => $order->id, 'provider' => $provider, 'settlement_account_id' => $accountId ?? (string) Str::ulid(),
        'external_id' => 'tr_x', 'provider_transaction_id' => 'tr_x', 'amount' => $order->total_gross, 'currency' => $order->currency,
    ]);

    return [$order, $lines];
}

/** @param  list<CreditNoteLineSelectionData>|null  $lines */
function moneyLimitRefundLinesAs(ApiToken $token, Order $order, ?array $lines = null): Order
{
    return app(ActorContext::class)->runAs(
        Actor::fromPrincipal($token),
        fn (): Order => app(RefundOrder::class)->handle($order, reasonCode: 'customer-request', creditLines: $lines),
    );
}

/**
 * #744 defect 1: a lost Mollie answer is not a refusal. The room stays taken, the
 * retry is refused as unclear, and the provider is not asked a second time.
 */
it('keeps the room and refuses the retry when a Mollie answer is lost after the refund was carried out', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_MOLLIE, 'provider_account_id' => null, 'credentials' => ['api_key' => 'live_x']]);
    $fake = new MoneyLimitMollieLosesAnswer;
    app()->instance(MollieApi::class, $fake);
    [$order, $lines] = moneyLimitTwoLineOrder(SettlementAccount::PROVIDER_MOLLIE, $account->id);
    $token = moneyLimitToken(5950);
    $selection = [new CreditNoteLineSelectionData($lines[0]->id, 1)];

    expect(fn () => moneyLimitRefundLinesAs($token, $order, $selection))->toThrow(RefundOutcomeUnclearException::class);

    // Mollie did refund 59.50. The ledger must not say the room is free.
    expect($fake->refunded)->toBe(['59.50'])
        ->and(ApiTokenMoneyMovement::query()->sole()->status)->toBe('reserved')
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0);

    // The retry is refused before any provider call: Mollie is not paid a second time.
    expect(fn () => moneyLimitRefundLinesAs($token, $order, $selection))->toThrow(MoneyMovementUnclear::class)
        ->and($fake->refunded)->toHaveCount(1);
});

/**
 * #744 defect 2: the same refund written differently is the same refund.
 */
it('finds the same movement key for the same lines in any order and form', function (array $first, array $second, int $quantity): void {
    $this->withBrand();
    [$order, $lines] = moneyLimitTwoLineOrder('spy', null, $quantity);
    app(SettlementAdapterRegistry::class)->register('spy', MoneyLimitSpyAdapter::class);
    $spy = app(MoneyLimitSpyAdapter::class);
    app()->instance(MoneyLimitSpyAdapter::class, $spy);
    $token = moneyLimitToken(100000);
    $pick = fn (array $spec): array => array_map(fn (array $s): CreditNoteLineSelectionData => new CreditNoteLineSelectionData($lines[$s[0]]->id, $s[1]), $spec);

    // The provider refuses: the row is released and keeps its key; the same refund written the other way takes it up again.
    $spy->failWith = 'refuse';
    expect(fn () => moneyLimitRefundLinesAs($token, $order, $pick($first)))->toThrow(ProviderRefusedRefundException::class);
    expect(fn () => moneyLimitRefundLinesAs($token, $order, $pick($second)))->toThrow(ProviderRefusedRefundException::class);

    expect(ApiTokenMoneyMovement::query()->count())->toBe(1, 'one refund, one key');
})->with([
    'reordered' => [[[0, 1], [1, 1]], [[1, 1], [0, 1]], 1],
    'merged' => [[[0, 1], [0, 1]], [[0, 2]], 2],
    'merged and reordered' => [[[1, 1], [0, 1], [1, 1]], [[0, 1], [1, 2]], 2],
]);

it('refuses the same refund written another way while the first is waiting on the provider', function (?array $first, ?array $second, int $quantity): void {
    $this->withBrand();
    [$order, $lines] = moneyLimitTwoLineOrder('spy', null, $quantity);
    app(SettlementAdapterRegistry::class)->register('spy', MoneyLimitSpyAdapter::class);
    $spy = app(MoneyLimitSpyAdapter::class);
    app()->instance(MoneyLimitSpyAdapter::class, $spy);
    $token = moneyLimitToken(100000);
    $pick = fn (?array $spec): ?array => $spec === null ? null : array_map(fn (array $s): CreditNoteLineSelectionData => new CreditNoteLineSelectionData($lines[$s[0]]->id, $s[1]), $spec);

    $refusal = null;
    $spy->during = function () use ($token, $order, $pick, $second, &$refusal): void {
        try {
            moneyLimitRefundLinesAs($token, $order->fresh(), $pick($second));
        } catch (Throwable $e) {
            $refusal = $e;
        }
    };

    moneyLimitRefundLinesAs($token, $order, $pick($first));

    expect($refusal)->toBeInstanceOf(MoneyMovementUnclear::class)
        ->and($spy->refunds)->toHaveCount(1, 'the provider is asked once');
})->with([
    'reordered' => [[[0, 1], [1, 1]], [[1, 1], [0, 1]], 1],
    'merged' => [[[0, 1], [0, 1]], [[0, 2]], 2],
    'a whole-order refund beside a line refund' => [[[0, 1]], null, 1],
    'a line refund beside a whole-order refund' => [null, [[0, 1]], 1],
]);

/**
 * #744 defect 2: a key is a hash of how a refund is written, so another form of
 * the same money has another key. While the token's earlier movement on the same
 * subject is unresolved, a movement that may not come twice waits for a person.
 */
it('refuses a movement on a subject where the same token holds an unresolved reservation, whatever its key', function (): void {
    $this->withBrand();
    $token = moneyLimitToken(100000);
    $limit = app(MoneyLimit::class);
    $on = fn (string $key, string $subject = 'order-1', bool $standsAlone = false): MoneyMovement => new MoneyMovement(MoneyActor::token($token->id), 1000, 'EUR', 'commerce.refund', 'order', $subject, $key, standsAlone: $standsAlone);

    $first = $limit->reserve($on('a'));

    // Another form of the same order: refused as unclear, no new row, audited.
    expect(fn () => $limit->reserve($on('b')))->toThrow(MoneyMovementUnclear::class)
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'extensibility.api-token.money-movement-refused')->count())->toBe(1);

    // A dry run answers the same.
    expect(fn () => app(DryRunContext::class)->run(fn () => $limit->reserve($on('b'))))->toThrow(MoneyMovementUnclear::class);

    // Another order, a reduction, which stands alone, and another token are not held up by it.
    expect($limit->reserve($on('c', 'order-2')))->toBeInstanceOf(MoneyReservation::class)
        ->and($limit->reserve($on('red:r', 'order-1', true)))->toBeInstanceOf(MoneyReservation::class);
    $otherToken = moneyLimitToken(100000);
    expect(app(MoneyLimit::class)->reserve(new MoneyMovement(MoneyActor::token($otherToken->id), 1000, 'EUR', 'commerce.refund', 'order', 'order-1', 'b')))->toBeInstanceOf(MoneyReservation::class);

    // Once the first is resolved (confirmed: it was paid and is recorded; or released: it was refused) the order is free again.
    $first->confirm();
    ApiTokenMoneyMovement::query()->where('movement_key', 'red:r')->update(['status' => 'confirmed']);
    expect($limit->reserve($on('b')))->toBeInstanceOf(MoneyReservation::class);
});

it('lets the window run out on an unresolved reservation of the same subject', function (): void {
    $this->withBrand();
    $token = moneyLimitToken(100000);
    $limit = app(MoneyLimit::class);
    $on = fn (string $key): MoneyMovement => new MoneyMovement(MoneyActor::token($token->id), 1000, 'EUR', 'commerce.refund', 'order', 'order-1', $key);

    $limit->reserve($on('a'));
    ApiTokenMoneyMovement::query()->update(['created_at' => now()->subHours(25)]);

    expect($limit->reserve($on('b')))->toBeInstanceOf(MoneyReservation::class);
});

/**
 * The reviewer's proof 5 (#744): a reduction's key may not pass again while the
 * first ask's outcome is unknown, or a repeat of the event would pay twice.
 */
it('does not ask the provider again for a reduction whose first refund ended unclear', function (): void {
    $this->withBrand();
    [$order] = moneyLimitOrder('119.00');
    $token = moneyLimitToken(100000);
    $limit = app(MoneyLimit::class);
    $reduction = new MoneyMovement(MoneyActor::token($token->id), 5950, 'EUR', 'commerce.refund', 'order', $order->id, 'red:r-1', standsAlone: true);

    $unclear = $limit->reserve($reduction);

    expect(fn () => $limit->reserve($reduction))->toThrow(MoneyMovementUnclear::class);

    // Paid but not recorded reads the same: a recorded one stops at RefundOrder's replay guard.
    $unclear->confirm();

    expect(fn () => $limit->reserve($reduction))->toThrow(MoneyMovementUnclear::class);

    // Only a definite refusal frees the key.
    ApiTokenMoneyMovement::query()->where('movement_key', 'red:r-1')->update(['status' => ApiTokenMoneyMovement::RELEASED]);

    expect($limit->reserve($reduction))->toBeInstanceOf(MoneyReservation::class);
});

it('never runs the unit refund listener a second time', function (): void {
    expect((new ReflectionClass(RefundUnitsOnRegistrationQuantityReduced::class))->getDefaultProperties()['tries'])->toBe(1);
});

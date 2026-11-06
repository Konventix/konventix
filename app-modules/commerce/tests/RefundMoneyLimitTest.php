<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Exceptions\PaymentNoLongerUnappliedException;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Listeners\RefundUnitsOnRegistrationQuantityReduced;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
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

    expect(fn () => moneyLimitRefundAs($token, $order))->toThrow(RuntimeException::class);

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

it('refuses the same key twice for a refund, counts a repeatable reduction once, and checks another key against what is left', function (): void {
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

    // ... a repeatable one (a reduction) is the same business event and is counted once.
    $reduction = new MoneyMovement($movement->actor, 1000, 'EUR', 'commerce.refund', 'order', $order->id, 'red:x', repeatable: true);
    $limit->reserve($reduction);
    $limit->reserve($reduction);

    expect(ApiTokenMoneyMovement::query()->count())->toBe(2);

    // Another key is another movement and is checked against what is left.
    $other = new MoneyMovement($movement->actor, 4000, 'EUR', 'commerce.refund', 'order', $order->id, 'other');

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

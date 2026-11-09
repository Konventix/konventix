<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Actions\ResolveRefundAttempt;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\RefundAttempt;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;

/**
 * #749: a reduction's refund that no token ledger covers is written down before the
 * provider is asked, and a second attempt waits for a person. Off by default.
 * Helpers are prefixed `attemptGuard` (Pest helpers are process-global).
 */
final class AttemptGuardSpyAdapter implements SettlementAdapter
{
    /** @var list<string> */
    public array $refunds = [];

    /** 'refuse' = a definite no; 'unclear' = a failure that leaves open whether money moved. */
    public ?string $failWith = null;

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        if ($this->failWith === 'refuse') {
            throw ProviderRefusedRefundException::refused('attempt-spy', 'no');
        }

        if ($this->failWith === 'unclear') {
            throw new RuntimeException('connection reset');
        }

        $this->refunds[] = $amount;

        return 're_attempt_'.count($this->refunds);
    }
}

/** @return array{0: Order, 1: AttemptGuardSpyAdapter} */
function attemptGuardOrder(): array
{
    $order = Order::factory()->paid()->create([
        'settles_type' => 'registration',
        'settles_id' => (string) Str::ulid(),
        'total_gross' => '119.00',
    ]);
    Invoice::factory()->forOrder($order)->create();
    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'attempt-spy',
        'settlement_account_id' => (string) Str::ulid(),
        'amount' => '119.00',
        'currency' => $order->currency,
    ]);

    app(SettlementAdapterRegistry::class)->register('attempt-spy', AttemptGuardSpyAdapter::class);
    $spy = app(AttemptGuardSpyAdapter::class);
    app()->instance(AttemptGuardSpyAdapter::class, $spy);

    return [$order, $spy];
}

function attemptGuardReduce(Order $order, string $key = 'red-1'): Order
{
    return app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'registration-quantity-reduced',
        amount: '59.50',
        reductionKey: $key,
        amountNet: '50.00',
        amountTax: '9.50',
    );
}

it('does nothing new by default: an unclear reduction asks the provider again when replayed, as in 0.42', function (): void {
    $this->withBrand();
    [$order, $spy] = attemptGuardOrder();
    $spy->failWith = 'unclear';

    expect(fn () => attemptGuardReduce($order))->toThrow(RefundOutcomeUnclearException::class);

    $spy->failWith = null;
    attemptGuardReduce($order);

    expect($spy->refunds)->toBe(['59.50'])
        ->and(RefundAttempt::withoutBrandScope()->count())->toBe(0);
});

it('writes the attempt down and does not ask the provider again after an unclear outcome', function (): void {
    config(['commerce.refunds.guard_unkeyed_reductions' => true]);
    $this->withBrand();
    [$order, $spy] = attemptGuardOrder();
    $spy->failWith = 'unclear';

    expect(fn () => attemptGuardReduce($order))->toThrow(RefundOutcomeUnclearException::class);
    expect(RefundAttempt::withoutBrandScope()->sole()->status)->toBe('asked');

    // The hand replay: refused as unclear, the provider is not asked.
    $spy->failWith = null;

    expect(fn () => attemptGuardReduce($order))->toThrow(RefundOutcomeUnclearException::class, 'no recorded outcome')
        ->and($spy->refunds)->toBe([])
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0)
        ->and(RefundAttempt::withoutBrandScope()->count())->toBe(1);
});

it('leaves no attempt behind when the provider definitely refuses, so a retry may ask', function (): void {
    config(['commerce.refunds.guard_unkeyed_reductions' => true]);
    $this->withBrand();
    [$order, $spy] = attemptGuardOrder();
    $spy->failWith = 'refuse';

    expect(fn () => attemptGuardReduce($order))->toThrow(ProviderRefusedRefundException::class)
        ->and(RefundAttempt::withoutBrandScope()->count())->toBe(0);

    $spy->failWith = null;
    attemptGuardReduce($order);

    expect($spy->refunds)->toBe(['59.50'])
        ->and(RefundAttempt::withoutBrandScope()->count())->toBe(0)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid);
});

it('does not block another reduction of the same order', function (): void {
    config(['commerce.refunds.guard_unkeyed_reductions' => true]);
    $this->withBrand();
    [$order, $spy] = attemptGuardOrder();
    $spy->failWith = 'unclear';

    expect(fn () => attemptGuardReduce($order, 'red-1'))->toThrow(RefundOutcomeUnclearException::class);

    $spy->failWith = null;
    attemptGuardReduce($order, 'red-2');

    expect($spy->refunds)->toBe(['59.50']);
});

it('lets a person settle the attempt: not paid frees the replay, paid keeps blocking, a token is refused', function (): void {
    config(['commerce.refunds.guard_unkeyed_reductions' => true]);
    $this->withBrand();
    [$order, $spy] = attemptGuardOrder();
    $spy->failWith = 'unclear';
    expect(fn () => attemptGuardReduce($order, 'red-1'))->toThrow(RefundOutcomeUnclearException::class);
    expect(fn () => attemptGuardReduce($order, 'red-2'))->toThrow(RefundOutcomeUnclearException::class);
    $spy->failWith = null;

    $first = RefundAttempt::withoutBrandScope()->where('attempt_key', 'red:red-1')->firstOrFail();
    $second = RefundAttempt::withoutBrandScope()->where('attempt_key', 'red:red-2')->firstOrFail();
    $dispatcher = app(ActionDispatcher::class);

    // A token never settles one, even holding the capability.
    expect(fn () => $dispatcher->as(Actor::fromPrincipal(ApiToken::factory()->create()))->dispatch(ResolveRefundAttempt::class, $first->id, 'not_paid'))
        ->toThrow(AuthorizationDenied::class);
    expect(RefundAttempt::withoutBrandScope()->count())->toBe(2);

    expect(fn () => $dispatcher->as(Actor::system('test'))->dispatch(ResolveRefundAttempt::class, $first->id, 'maybe'))
        ->toThrow(InvalidArgumentException::class);

    $dispatcher->as(Actor::system('test'))->dispatch(ResolveRefundAttempt::class, $first->id, 'not_paid');
    $dispatcher->as(Actor::system('test'))->dispatch(ResolveRefundAttempt::class, $second->id, 'paid');

    expect(RefundAttempt::withoutBrandScope()->sole()->status)->toBe('paid')
        ->and(AuditLogEntry::query()->where('action', ResolveRefundAttempt::AUDIT_RESOLVED)->count())->toBe(2);

    // Settled twice: refused, nothing overwritten.
    expect(fn () => $dispatcher->as(Actor::system('test'))->dispatch(ResolveRefundAttempt::class, $second->id, 'not_paid'))
        ->toThrow(InvalidArgumentException::class);

    // Found unpaid: the replay asks the provider. Found paid: it never does.
    attemptGuardReduce($order, 'red-1');
    expect($spy->refunds)->toHaveCount(1);
    $spy->refunds = [];

    expect(fn () => attemptGuardReduce($order, 'red-2'))->toThrow(RefundOutcomeUnclearException::class)
        ->and($spy->refunds)->toBe([]);
});

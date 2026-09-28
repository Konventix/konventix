<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Brands\BrandContext;
use RuntimeException;

/**
 * What choosing a deferred provider does (ADR-0071 point 3, spec §3.1):
 * one `pending` payment on the chosen row, `orders.settlement_due_on`, and
 * the two contract events — nothing else. The order stays `pending` (or
 * `payment_reversed`, ADR-0057 point 3), holds what it holds, and waits.
 *
 * - **Idempotent per account.** A double submit or a reload of `start`
 *   finds the pending row this account already wrote and returns it: no
 *   second row, no second event.
 * - **One deferred row at a time.** Choosing the other deferred provider
 *   expires the superseded row, so the order never waits on two.
 * - **Events after commit** (.ai/rules/src.md): built here, dispatched by
 *   `DB::afterCommit()` with the ambient brand restored around them.
 *
 * The order row is locked first, so two concurrent starts serialise on it.
 */
final class StartDeferredSettlement
{
    private const string SETTLES_CART = 'cart';

    private const string KIND_REGISTRATION = 'registration';

    public function handle(SettlementAccount $account, Order $order, ?CarbonInterface $dueOn): Payment
    {
        return DB::transaction(function () use ($account, $order, $dueOn): Payment {
            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [OrderStatus::Pending, OrderStatus::PaymentReversed], true)) {
                throw new RuntimeException(sprintf(
                    'Order [%s] is not awaiting payment (status: %s); no deferred settlement can start.',
                    $locked->id,
                    $locked->status->value,
                ));
            }

            $open = Payment::withoutBrandScope()
                ->where('order_id', $locked->id)
                ->where('status', PaymentStatus::Pending)
                ->whereIn('provider', SettlementAccount::DEFERRED_PROVIDERS)
                ->get();

            $already = $open->firstWhere('settlement_account_id', $account->id);

            if ($already !== null) {
                return $already;
            }

            foreach ($open as $superseded) {
                $superseded->forceFill(['status' => PaymentStatus::Expired])->save();
            }

            $payment = new Payment([
                'order_id' => $locked->id,
                'settlement_account_id' => $account->id,
                'provider' => $account->provider,
                'status' => PaymentStatus::Pending,
                'amount' => $locked->total_gross,
                'currency' => $locked->currency,
                'external_id' => null,
            ]);
            // brand_id from the order, not ambient context (ADR-0010).
            $payment->forceFill(['brand_id' => $locked->brand_id])->save();

            $dueOnDate = $dueOn?->toDateString();
            $locked->forceFill(['settlement_due_on' => $dueOnDate])->save();

            $this->dispatchAfterCommit($this->eventsFor($locked, $account, $dueOnDate));

            return $payment;
        });
    }

    /**
     * @return list<object>
     */
    private function eventsFor(Order $order, SettlementAccount $account, ?string $dueOn): array
    {
        $events = [new OrderSettlementDeferred(
            orderId: $order->id,
            brandId: $order->brand_id,
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            provider: $account->provider,
            settlementAccountId: $account->id,
            dueOn: $dueOn,
        )];

        if ($order->settles_type !== self::SETTLES_CART) {
            return $events;
        }

        $lines = OrderLine::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('settles_kind', self::KIND_REGISTRATION)
            ->whereNotNull('settles_ref')
            ->orderBy('position')
            ->get();

        foreach ($lines as $line) {
            $events[] = new OrderLineSettlementDeferred(
                orderId: $order->id,
                brandId: $order->brand_id,
                kind: self::KIND_REGISTRATION,
                refId: (string) $line->settles_ref,
                orderRequestKey: $order->request_key,
                provider: $account->provider,
                settlementAccountId: $account->id,
                dueOn: $dueOn,
            );
        }

        return $events;
    }

    /**
     * @param  list<object>  $events
     */
    private function dispatchAfterCommit(array $events): void
    {
        $brand = app(BrandContext::class)->current();

        DB::afterCommit(static function () use ($events, $brand): void {
            $dispatch = static function () use ($events): void {
                foreach ($events as $event) {
                    event($event);
                }
            };

            if ($brand === null) {
                $dispatch();

                return;
            }

            app(BrandContext::class)->withBrand($brand, $dispatch);
        });
    }
}

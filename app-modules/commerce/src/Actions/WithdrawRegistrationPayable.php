<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\Concerns\LocksTheCartBeforeItsLines;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * ADR-0081 (§4.4): a registration that ended — cancelled or rejected — can
 * no longer be paid, so its open payable is withdrawn.
 *
 * - A **live cart line** is deleted outright. This is not the buyer taking
 *   the line out (#219): there is no undo window and no `CartLineRemoved`,
 *   because the registration it would restore is already over. A
 *   registration line holds no stock, so nothing is released; the cart's
 *   expiry is left alone — this is not the shopper's activity.
 * - A **pending order that settles only this registration** (a direct
 *   registration order, or a cart order whose every line is this
 *   registration) is cancelled, and reported after commit as every other
 *   canceller does: `OrderCancelled`, and for a cart order one
 *   `OrderLineCancelled`, reason `registration_cancelled`. Registration's
 *   own `OrderLineCancelled` listeners map only `reversal_unpaid` and
 *   `order_refunded`, so this cannot loop back into a second cancellation.
 * - A **mixed cart order** (the registration next to other lines) is left
 *   pending: the other lines are still owed, and cutting one out of a
 *   half-paid-for order is an operator's decision. It is logged.
 * - A paid order is never touched.
 *
 * Rows are found by the registration's id with the brand scope escaped: the
 * Registration events carry no brand id and the listener runs wherever the
 * cancelling Action ran, including the admin host.
 */
final class WithdrawRegistrationPayable implements AuthorizesRows, AuthorizingAction
{
    use LocksTheCartBeforeItsLines;

    public const string REASON_REGISTRATION_CANCELLED = 'registration_cancelled';

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * Reacts to `RegistrationCancelled` / `RegistrationRejected` as
     * `commerce:registration-ended`; no person ever dispatches it.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(string $registrationId): void
    {
        $this->deleteLiveCartLines($registrationId);

        $orderIds = Order::withoutBrandScope()
            ->where('status', OrderStatus::Pending)
            ->where(function ($query) use ($registrationId): void {
                $query->where(fn ($direct) => $direct->where('settles_type', 'registration')->where('settles_id', $registrationId))
                    ->orWhereIn('id', OrderLine::withoutBrandScope()
                        ->select('order_id')
                        ->where('settles_kind', CartLineKind::Registration->value)
                        ->where('settles_ref', $registrationId));
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach ($orderIds as $orderId) {
            /** @var list<object> $events */
            $events = DB::transaction(fn (): array => $this->cancelOrder((string) $orderId, $registrationId));

            foreach ($events as $event) {
                event($event);
            }
        }
    }

    private function deleteLiveCartLines(string $registrationId): void
    {
        $lines = CartLine::withoutBrandScope()
            ->where('kind', CartLineKind::Registration)
            ->where('ref_id', $registrationId)
            ->whereNull('removed_at')
            ->get(['id', 'cart_id']);

        foreach ($lines as $line) {
            DB::transaction(function () use ($line): void {
                // The cart before its lines (#233), then the line again: it
                // may have been checked out into an order meanwhile.
                $this->lockCart($line->cart_id);

                CartLine::withoutBrandScope()->whereKey($line->getKey())->whereNull('removed_at')->delete();
            });
        }
    }

    /**
     * @return list<object> the events to dispatch once the transaction has committed
     */
    private function cancelOrder(string $orderId, string $registrationId): array
    {
        $order = Order::withoutBrandScope()->whereKey($orderId)->lockForUpdate()->first();

        if ($order === null || $order->status !== OrderStatus::Pending) {
            return [];
        }

        $isDirect = $order->settles_type === 'registration' && $order->settles_id === $registrationId;

        $lines = OrderLine::withoutBrandScope()
            ->where('order_id', $order->id)
            ->orderBy('position')
            ->get();

        if (! $isDirect) {
            $onlyThisRegistration = $lines->isNotEmpty() && $lines->every(
                static fn (OrderLine $line): bool => $line->settles_kind === CartLineKind::Registration->value
                    && $line->settles_ref === $registrationId,
            );

            if (! $onlyThisRegistration) {
                Log::warning('A registration ended but its pending order also settles other lines; the order was left pending.', [
                    'order_id' => $order->id,
                    'registration_id' => $registrationId,
                ]);

                return [];
            }
        }

        $order->forceFill(['status' => OrderStatus::Cancelled])->save();

        $cancelledAt = now()->toIso8601String();

        $events = [new OrderCancelled(
            orderId: $order->id,
            brandId: $order->brand_id,
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            cancelledByUserId: null,
            reasonCode: self::REASON_REGISTRATION_CANCELLED,
            creditNoteId: null,
            cancelledAt: $cancelledAt,
        )];

        if (! $isDirect) {
            foreach ($lines as $line) {
                $events[] = new OrderLineCancelled(
                    orderId: $order->id,
                    brandId: $order->brand_id,
                    kind: (string) $line->settles_kind,
                    refId: (string) $line->settles_ref,
                    orderRequestKey: $order->request_key,
                    reasonCode: self::REASON_REGISTRATION_CANCELLED,
                    cancelledByUserId: null,
                    cancelledAt: $cancelledAt,
                );
            }
        }

        return $events;
    }
}

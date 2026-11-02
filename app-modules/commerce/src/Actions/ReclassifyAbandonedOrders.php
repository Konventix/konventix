<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * D-CHK-07 (ADR-0094, #649): the cart orders the checkout-grace sweep
 * cancelled before 0.37.0 that were abandoned checkouts all along move to
 * `OrderStatus::Abandoned`, so the lists hide them, the purge reaches them
 * and the history reads the same as for every checkout abandoned since.
 * Run once per instance after the rollout, as
 * `commerce:reclassify-abandoned-orders` — `--dry-run` first.
 *
 * An order is moved when all of this holds:
 *
 * - it is a `cancelled` cart order sold on this instance (not copied in,
 *   #295);
 * - `Orders\AbandonedCheckouts` says it was nothing but a checkout: no
 *   invoice, no credit note, no money, no booking, every attempt ended for
 *   an abandon reason;
 * - its cart is `expired` and still holds a line — the mark the grace sweep
 *   leaves (it releases the lines and keeps them). The one other canceller
 *   of an unpaid cart order, `WithdrawRegistrationPayable` (a registration
 *   ended first, `registration_cancelled`), deletes the line it withdraws,
 *   and an order cancelled for that reason stays cancelled.
 *
 * Nothing is announced: the cancellation was reported when it happened, and
 * a second `OrderCancelled` would release what was released already. Only
 * the status moves, with `abandoned_at` set to the moment the order was last
 * written — the sweep's cancellation, as near as the row can tell — so the
 * thirty-day retention counts from then. Each move is audited
 * (`commerce.order.reclassified-abandoned`) as the dispatching system
 * actor.
 *
 * Idempotent: a moved order is no longer `cancelled`, so a second run finds
 * nothing. Every condition is asked again under the order's lock.
 */
final class ReclassifyAbandonedOrders implements AuthorizesRows, AuthorizingAction
{
    public const string AUDIT_ACTION = 'commerce.order.reclassified-abandoned';

    private const string SETTLES_CART = 'cart';

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    /**
     * Rewrites order states across every brand: a system path only.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    /**
     * @return list<Order> the orders moved — or, with `$dryRun`, the orders
     *                     that would be, none of them written
     */
    public function handle(bool $dryRun = false): array
    {
        /** @var list<Order> $candidates */
        $candidates = self::candidates()->orderBy('created_at')->orderBy('id')->get()->all();

        if ($dryRun) {
            return $candidates;
        }

        $moved = [];

        foreach ($candidates as $candidate) {
            $order = $this->reclassify($candidate->id);

            if ($order !== null) {
                $moved[] = $order;
            }
        }

        return $moved;
    }

    /**
     * @return Builder<Order>
     */
    private static function candidates(): Builder
    {
        return Order::withoutBrandScope()
            ->where('status', OrderStatus::Cancelled)
            ->where('settles_type', self::SETTLES_CART)
            ->whereNull('legacy_source')
            ->whereNotExists(Order::invoiceExists())
            ->whereNotExists(AbandonedCheckouts::creditNoteExists())
            ->whereNotExists(AbandonedCheckouts::disqualifyingPaymentExists())
            ->whereExists(static fn (QueryBuilder $carts): QueryBuilder => $carts
                ->select(DB::raw('1'))
                ->from('carts')
                ->whereColumn('carts.checked_out_order_id', 'orders.id')
                ->where('carts.status', CartStatus::Expired->value)
                ->whereExists(static fn (QueryBuilder $lines): QueryBuilder => $lines
                    ->select(DB::raw('1'))
                    ->from('cart_lines')
                    ->whereColumn('cart_lines.cart_id', 'carts.id')));
    }

    private function reclassify(string $orderId): ?Order
    {
        return DB::transaction(function () use ($orderId): ?Order {
            $order = Order::withoutBrandScope()->whereKey($orderId)->lockForUpdate()->first();

            if ($order === null || ! self::candidates()->whereKey($orderId)->exists()) {
                return null;
            }

            $abandonedAt = $order->updated_at ?? now();

            $order->forceFill([
                'status' => OrderStatus::Abandoned,
                'abandoned_at' => $abandonedAt,
            ])->save();

            $this->auditRecorder->record(
                action: self::AUDIT_ACTION,
                subjectId: $order->id,
                brandId: $order->brand_id,
                context: [
                    'previous_status' => OrderStatus::Cancelled->value,
                    'abandoned_at' => $abandonedAt->toIso8601String(),
                    'total_gross' => (string) $order->total_gross,
                    'currency' => $order->currency,
                ],
            );

            return $order;
        });
    }
}

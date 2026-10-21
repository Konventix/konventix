<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Actions\Concerns\LocksMoneyRowsInOneOrder;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\OrderLinePrepared;
use Konventix\Commerce\Exceptions\HandoverRefusedException;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A packer marks a goods line of a pickup order as prepared: packed and
 * waiting at the pickup point (D-COM-24, ADR-0087 point 4). `paid` →
 * `prepared`, never back; preparing a line that is already prepared changes
 * nothing and announces nothing (a double click at the packing table), and a
 * line already handed over is refused.
 *
 * Authorised with the shop's own management capability
 * (`commerce.manage-products`): D-COM-31 gives the handover "the existing
 * order-management permission", which the shop's starting role
 * (`commerce.shop-manager`, ADR-0045) already holds — no new capability. The
 * row rule is the console's: the line's brand inside the resolved console
 * scope.
 *
 * The order row is locked first, then the line — the money path's order
 * (`LocksMoneyRowsInOneOrder`), so a refund of the same order waits. Audited
 * through `OrderLinePrepared` (an `AuditableEvent`), dispatched after the
 * commit as the dispatching person.
 *
 * F5d builds the console on it; nothing calls it from a screen yet.
 */
final class MarkLinePrepared implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use LocksMoneyRowsInOneOrder;

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @throws HandoverRefusedException
     */
    public function handle(OrderLine $line): OrderLine
    {
        return DB::transaction(function () use ($line): OrderLine {
            $order = $this->lockOrder($line->order_id);

            if ($order === null || $order->status !== OrderStatus::Paid) {
                throw HandoverRefusedException::orderNotPaid();
            }

            $locked = OrderLine::withoutBrandScope()->whereKey($line->getKey())->lockForUpdate()->firstOrFail();

            return match ($locked->fulfillment_status) {
                null => throw HandoverRefusedException::nothingToHandOver(),
                FulfillmentStatus::HandedOver => throw HandoverRefusedException::alreadyHandedOver(),
                FulfillmentStatus::Prepared => $locked,
                FulfillmentStatus::Paid => $this->prepare($locked),
            };
        });
    }

    private function prepare(OrderLine $line): OrderLine
    {
        $line->forceFill([
            'fulfillment_status' => FulfillmentStatus::Prepared,
            'prepared_at' => now(),
        ])->save();

        AfterCommit::dispatch(new OrderLinePrepared(
            orderLineId: (string) $line->getKey(),
            orderId: $line->order_id,
            brandId: $line->brand_id,
            quantity: $line->quantity,
            preparedAt: now()->toIso8601String(),
        ));

        return $line;
    }
}

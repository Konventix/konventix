<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\CancelsUnpaidOrdersInBulk;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Orders\BulkCancelOutcome;
use Konventix\Commerce\Orders\UnpaidOrderSelection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\MovesMoney;

/**
 * An operator gives up every bank-transfer order whose due day has passed
 * (#359): each pending order with an open transfer payment and a
 * `settlement_due_on` before today in its own brand's calendar goes through
 * `CancelUnpaidOrder`, one transaction each, with a per-order result. Nothing
 * runs this on a schedule (ADR-0071 point 7): it is a person's decision, taken
 * on the list `OverdueBankTransferOrdersQuery` showed them.
 *
 * Argument `[0]` is the list of brand ULIDs (`ConsoleScope::brandIds()`);
 * every one must be inside the person's console scope. Argument `[1]` is the
 * list of order ids the operator confirmed on the preview: only those are
 * cancelled, and only while they are still overdue.
 */
final class CancelOverdueBankTransferOrders implements AuthorizingAction, MovesMoney
{
    use CancelsUnpaidOrdersInBulk;
    use ChecksConsoleBrand;

    public function __construct(
        private readonly CancelUnpaidOrder $cancelUnpaidOrder,
        private readonly UnpaidOrderSelection $selection,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrands($actor, $arguments[0] ?? []);
    }

    /**
     * @param  list<string>  $brandIds
     * @param  list<string>|null  $orderIds  the orders the operator confirmed on the preview
     */
    public function handle(array $brandIds, ?array $orderIds = null): BulkCancelOutcome
    {
        $scope = fn () => Order::withoutBrandScope()->whereIn('brand_id', $brandIds);

        return $this->cancelEach(
            $this->selection->overdueBankTransfer($scope(), $brandIds),
            $scope(),
            $this->cancelUnpaidOrder,
            $orderIds,
            // Under the order lock: an extend or a payment since the selection
            // took the order out of the overdue set.
            fn (Order $locked): bool => $this->selection
                ->overdueBankTransfer($scope()->whereKey($locked->getKey()), $brandIds)
                ->exists(),
        );
    }
}

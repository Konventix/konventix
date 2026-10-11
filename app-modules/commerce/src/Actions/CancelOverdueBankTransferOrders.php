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

/**
 * An operator gives up every bank-transfer order whose due day has passed
 * (#359): each pending order with an open transfer payment and a
 * `settlement_due_on` before today in its own brand's calendar goes through
 * `CancelUnpaidOrder`, one transaction each, with a per-order result. Nothing
 * runs this on a schedule (ADR-0071 point 7): it is a person's decision, taken
 * on the list `OverdueBankTransferOrdersQuery` showed them.
 *
 * Argument `[0]` is the list of brand ULIDs (`ConsoleScope::brandIds()`);
 * every one must be inside the person's console scope.
 */
final class CancelOverdueBankTransferOrders implements AuthorizingAction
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
     */
    public function handle(array $brandIds): BulkCancelOutcome
    {
        return $this->cancelEach($this->selection->overdueBankTransfer(
            Order::withoutBrandScope()->whereIn('brand_id', $brandIds),
            $brandIds,
        ), $this->cancelUnpaidOrder);
    }
}

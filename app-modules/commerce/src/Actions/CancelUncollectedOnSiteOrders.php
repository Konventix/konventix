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
 * After an event, an operator gives up every on-site order nobody paid at the
 * door (#359): each pending order of the event (`orders.event_id`) with an
 * open on-site payment goes through `CancelUnpaidOrder`, one transaction each,
 * with a per-order result. The POS page offers the button (#360); nothing
 * runs this on a schedule.
 *
 * Argument `[0]` is the event ULID, `[1]` the list of brand ULIDs the run may
 * touch (`ConsoleScope::brandIds()`), each inside the person's console scope, and the optional `[2]` is the list
 * of order ids the operator confirmed on the preview (see
 * `CancelOverdueBankTransferOrders`).
 */
final class CancelUncollectedOnSiteOrders implements AuthorizingAction, MovesMoney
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
        return $this->mayActOnBrands($actor, $arguments[1] ?? []);
    }

    /**
     * @param  list<string>  $brandIds
     * @param  list<string>|null  $orderIds  the orders the operator confirmed on the preview
     */
    public function handle(string $eventId, array $brandIds, ?array $orderIds = null): BulkCancelOutcome
    {
        $scope = fn () => Order::withoutBrandScope()->whereIn('brand_id', $brandIds);

        return $this->cancelEach(
            $this->selection->uncollectedOnSite($scope(), $eventId),
            $scope(),
            $this->cancelUnpaidOrder,
            $orderIds,
            fn (Order $locked): bool => $this->selection
                ->uncollectedOnSite($scope()->whereKey($locked->getKey()), $eventId)
                ->exists(),
        );
    }
}

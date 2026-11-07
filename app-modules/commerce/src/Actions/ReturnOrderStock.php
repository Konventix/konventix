<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\StockReleaseSelectionData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Refunds\ReleaseOrderStock;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * "Return to stock" on the order page (#190): a cancelled or refunded PAID
 * order carries the note "stock not released" until an operator has dealt
 * with its product lines. They tick the lines whose goods were never handed
 * out; those units go back, once per unit. When the rest was handed out
 * after all, `$handedOut` says so and the note is cleared; it also clears
 * by itself once every product line is back.
 *
 * Authorised like a refund (`IssueRefunds`): it undoes a sale's stock side.
 * No money moves, so the pick is validated strictly, in the order's own
 * transaction.
 */
final class ReturnOrderStock implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public const string AUDIT_HANDLED = 'commerce.order.stock-marked-handed-out';

    public static function capability(): BackedEnum
    {
        return Permission::IssueRefunds;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly ReleaseOrderStock $releaseOrderStock,
        private readonly AuditRecorder $auditRecorder,
    ) {}

    /**
     * @param  list<StockReleaseSelectionData>  $stockReleases
     */
    public function handle(Order $order, array $stockReleases, bool $handedOut = false, ?string $actorUserId = null): Order
    {
        if ($stockReleases === [] && ! $handedOut) {
            throw OrderRefusedException::because(__('Pick the lines to put back into stock, or say the rest was handed out.'));
        }

        return DB::transaction(function () use ($order, $stockReleases, $handedOut, $actorUserId): Order {
            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [OrderStatus::Cancelled, OrderStatus::Refunded], true) || $locked->stock_note === null) {
                throw OrderRefusedException::because(__('This order has no stock waiting to be put back.'));
            }

            if ($stockReleases !== []) {
                $this->releaseOrderStock->validate($locked, $stockReleases);
                $this->releaseOrderStock->release($locked, $stockReleases, $actorUserId);
            }

            if ($handedOut) {
                $this->auditRecorder->record(
                    action: self::AUDIT_HANDLED,
                    subjectId: (string) $locked->getKey(),
                    brandId: $locked->brand_id,
                    context: [
                        'stock_note' => $locked->stock_note,
                        'remaining_lines' => OrderLine::withoutBrandScope()
                            ->where('order_id', $locked->getKey())
                            ->where('settles_kind', 'product')
                            ->whereRaw(OrderLine::STOCK_RELEASABLE_SQL.' > 0')
                            ->orderBy('position')
                            ->get()
                            ->map(static fn (OrderLine $line): string => $line->getKey().' x'.$line->stockReleasable())
                            ->implode(', '),
                    ],
                    actorUserId: $actorUserId,
                );
                $locked->forceFill(['stock_note' => null])->save();
            } else {
                $this->releaseOrderStock->syncNote($locked);
            }

            return $locked->refresh();
        });
    }
}

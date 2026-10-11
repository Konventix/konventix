<?php

declare(strict_types=1);

namespace Konventix\Commerce\Refunds;

use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Data\StockReleaseSelectionData;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Audit\AuditRecorder;
use RuntimeException;

/**
 * Puts product stock back for named order lines when an operator cancels or
 * refunds a PAID order (#190).
 *
 * A paid order's goods may already have been handed out, so cancelling it
 * never releases stock by itself; the operator says, per product line,
 * "not handed out yet". This is a collaborator of `RefundOrder` /
 * `RecordRefund` (which authorise), not an Action: it neither authorises nor
 * is reachable on its own. `validate()` runs before any money moves,
 * `release()` inside the order transaction.
 */
final class ReleaseOrderStock
{
    public const string AUDIT_RELEASED = 'commerce.order.stock-released';

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    /**
     * Refuses a pick that names a line which is not a product line of this
     * order, a duplicate, or more units than the line still has unreleased.
     *
     * @param  list<StockReleaseSelectionData>  $selection
     * @return array<string, OrderLine> the picked lines by id
     */
    public function validate(Order $order, array $selection): array
    {
        $ids = array_map(static fn (StockReleaseSelectionData $s): string => $s->orderLineId, $selection);

        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException(__('A product line can only be put back into stock once per request.'));
        }

        $lines = OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('settles_kind', 'product')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(fn (OrderLine $line): string => (string) $line->getKey());

        foreach ($selection as $pick) {
            $line = $lines->get($pick->orderLineId);

            if ($line === null || $line->settles_ref === null) {
                throw new RuntimeException(__('The line to put back into stock is not a product line of this order.'));
            }

            if ($pick->quantity > $line->quantity - $line->stock_released) {
                throw new RuntimeException(__('More units were picked for ":item" than are left to put back into stock.', ['item' => $line->label]));
            }
        }

        return $lines->all();
    }

    /**
     * Call inside the order transaction. Variants are locked in primary-key
     * order, as every other stock path does.
     *
     * @param  list<StockReleaseSelectionData>  $selection
     */
    public function release(Order $order, array $selection, ?string $actorUserId): void
    {
        if ($selection === []) {
            return;
        }

        DB::transaction(function () use ($order, $selection, $actorUserId): void {
            $lines = $this->validate($order, $selection);

            $byVariant = [];

            foreach ($selection as $pick) {
                $variantId = (string) $lines[$pick->orderLineId]->settles_ref;
                $byVariant[$variantId] = ($byVariant[$variantId] ?? 0) + $pick->quantity;
            }

            $variants = ProductVariant::withoutBrandScope()
                ->whereKey(array_keys($byVariant))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($variants as $variant) {
                $variant->releaseStock($byVariant[$variant->getKey()]);
            }

            foreach ($selection as $pick) {
                $lines[$pick->orderLineId]->forceFill([
                    'stock_released' => $lines[$pick->orderLineId]->stock_released + $pick->quantity,
                ])->save();
            }

            $this->auditRecorder->record(
                action: self::AUDIT_RELEASED,
                subjectId: (string) $order->getKey(),
                brandId: $order->brand_id,
                context: [
                    'lines' => implode(', ', array_map(
                        static fn (StockReleaseSelectionData $p): string => $p->orderLineId.' x'.$p->quantity,
                        $selection,
                    )),
                ],
                actorUserId: $actorUserId,
            );
        });
    }
}

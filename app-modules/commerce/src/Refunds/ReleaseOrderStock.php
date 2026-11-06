<?php

declare(strict_types=1);

namespace Konventix\Commerce\Refunds;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Data\StockReleaseSelectionData;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Audit\AuditRecorder;

/**
 * Puts product stock back for named order lines when an operator cancels or
 * refunds a PAID order (#190).
 *
 * A paid order's goods may already have been handed out, so cancelling it
 * never releases stock by itself; the operator says, per product line,
 * "not handed out yet". Where the shop recorded a handover (F5b,
 * `handed_over_quantity`) those units are out of reach outright (#597): they
 * left with the buyer, and putting them back would let the shop sell them a
 * second time. This is a collaborator of `RefundOrder` /
 * `RecordRefund` (which authorise), not an Action: it neither authorises nor
 * is reachable on its own. `validate()` (strict) runs before any money moves,
 * `release()` (lenient, never throws) inside the order transaction.
 */
final class ReleaseOrderStock
{
    public const string AUDIT_RELEASED = 'commerce.order.stock-released';

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    /**
     * Refuses a pick that names a line which is not a product line of this
     * order, a duplicate, or more units than the line still has unreleased —
     * handed-over units are never unreleased (`OrderLine::stockReleasable()`).
     *
     * @param  list<StockReleaseSelectionData>  $selection
     * @return array<string, OrderLine> the picked lines by id
     */
    public function validate(Order $order, array $selection): array
    {
        $ids = array_map(static fn (StockReleaseSelectionData $s): string => $s->orderLineId, $selection);

        if (count($ids) !== count(array_unique($ids))) {
            throw OrderRefusedException::because(__('A product line can only be put back into stock once per request.'));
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
                throw OrderRefusedException::because(__('The line to put back into stock is not a product line of this order.'));
            }

            if ($pick->quantity > $line->stockReleasable()) {
                throw OrderRefusedException::because(__('More units were picked for ":item" than are left to put back into stock.', ['item' => $line->label]));
            }
        }

        return $lines->all();
    }

    /**
     * Call inside the order transaction. Lenient on purpose: by the time this
     * runs the provider may already have refunded, so it must never throw.
     * Each pick is clamped to what the line still has unreleased (a line that
     * is gone, or not a product line of this order, is skipped), the lines
     * and then the variants are locked (variants in primary-key order, as
     * every other stock path does), and the audit row records what was
     * really put back. The strict check belongs before any money moves:
     * `validate()`.
     *
     * @param  list<StockReleaseSelectionData>  $selection
     * @return array<string, int> units actually released, by order line id
     */
    public function release(Order $order, array $selection, ?string $actorUserId): array
    {
        if ($selection === []) {
            return [];
        }

        return DB::transaction(function () use ($order, $selection, $actorUserId): array {
            $lines = OrderLine::withoutBrandScope()
                ->where('order_id', $order->getKey())
                ->where('settles_kind', 'product')
                ->whereIn('id', array_map(static fn (StockReleaseSelectionData $s): string => $s->orderLineId, $selection))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (OrderLine $line): string => (string) $line->getKey());

            /** @var array<string, int> $released */
            $released = [];
            $byVariant = [];

            foreach ($selection as $pick) {
                $line = $lines->get($pick->orderLineId);
                $left = $line === null || $line->settles_ref === null
                    ? 0
                    : $line->stockReleasable();
                $take = min($pick->quantity, $left);

                if ($take < $pick->quantity) {
                    Log::warning('Fewer units went back to stock than the operator picked; the rest was already released, handed over, or the line is gone (#190).', [
                        'order_id' => $order->getKey(),
                        'order_line_id' => $pick->orderLineId,
                        'picked' => $pick->quantity,
                        'released' => $take,
                    ]);
                }

                if ($take === 0 || $line === null) {
                    continue;
                }

                $line->stock_released += $take;
                $released[$pick->orderLineId] = ($released[$pick->orderLineId] ?? 0) + $take;
                $variantId = (string) $line->settles_ref;
                $byVariant[$variantId] = ($byVariant[$variantId] ?? 0) + $take;
            }

            if ($released === []) {
                return [];
            }

            $variants = ProductVariant::withoutBrandScope()
                ->whereKey(array_keys($byVariant))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($variants as $variant) {
                $variant->releaseStock($byVariant[$variant->getKey()]);
            }

            foreach (array_keys($released) as $lineId) {
                $lines[$lineId]->save();
            }

            $this->auditRecorder->record(
                action: self::AUDIT_RELEASED,
                subjectId: (string) $order->getKey(),
                brandId: $order->brand_id,
                context: [
                    'lines' => implode(', ', array_map(
                        static fn (string $lineId, int $quantity): string => $lineId.' x'.$quantity,
                        array_keys($released),
                        $released,
                    )),
                ],
                actorUserId: $actorUserId,
            );

            return $released;
        });
    }

    /**
     * Whether any product line of the order still has units nobody put back
     * and nobody handed over.
     */
    public function hasUnreleased(Order $order): bool
    {
        return OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('settles_kind', 'product')
            ->whereRaw(OrderLine::STOCK_RELEASABLE_SQL.' > 0')
            ->exists();
    }

    /**
     * The order-page note "stock not released": set while a product line has
     * units left, cleared when every one is back (or the order has none).
     * Call inside the order transaction, on the locked row.
     */
    public function syncNote(Order $order): void
    {
        $note = $this->hasUnreleased($order) ? CancelOrderForUnpaidReversal::STOCK_NOTE : null;

        if ($order->stock_note !== $note) {
            $order->forceFill(['stock_note' => $note])->save();
        }
    }
}

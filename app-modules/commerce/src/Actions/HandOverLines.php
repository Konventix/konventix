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
use Konventix\Commerce\Events\OrderLineHandedOver;
use Konventix\Commerce\Exceptions\HandoverRefusedException;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * The pickup point hands over goods of one pickup order (D-COM-24,
 * ADR-0087 point 4): for each chosen line, how many units — a partial
 * handover is allowed, the rest stays for later. A line is `handed_over` once
 * nothing is left to give out (credited units, which a refund took back, do
 * not count as left); until then it stays `prepared` and
 * `handed_over_quantity` counts what already left. Handing over a line
 * nobody marked prepared prepares it on the way — the status still only
 * moves forward, and the packers' step is not a gate at a busy pickup point.
 *
 * Refused, before anything is written (`HandoverRefusedException`): an order
 * that is not paid (a refunded or reversed one included), no lines or a
 * quantity below one, a line of another order or without a status, more
 * units than are left, and — D-COM-33 — a line whose product is restricted
 * to 16 or 18 without the confirmation that the person collecting is old
 * enough. Who collects is not asked: whoever shows the code (D-COM-23).
 *
 * Authorised like `MarkLinePrepared` (`commerce.manage-products`, D-COM-31),
 * the order's brand inside the resolved console scope; every line handed over
 * is audited through `OrderLineHandedOver`, after the commit, as the person
 * who dispatched it. The order row is locked first, then its lines
 * (`LocksMoneyRowsInOneOrder`), so a refund of the same order waits and the
 * credited quantities read here are the committed ones.
 *
 * F5c's pickup code and F5d's console call it; the entrance PWA reaches it
 * later through Platform's `PickupHandover` contract (ADR-0087 point 6).
 */
final class HandOverLines implements AuthorizesRows, AuthorizingAction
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
     * @param  array<string, int>  $quantities  order line id => units handed over now
     * @param  bool  $ageConfirmed  the person handing over confirmed the collector's age (D-COM-33)
     * @return list<OrderLine> the lines handed over, as they now stand
     *
     * @throws HandoverRefusedException
     */
    public function handle(Order $order, array $quantities, bool $ageConfirmed = false): array
    {
        $quantities = array_filter($quantities, static fn (int $quantity): bool => $quantity !== 0);

        if ($quantities === [] || min($quantities) < 1) {
            throw HandoverRefusedException::noLines();
        }

        return DB::transaction(function () use ($order, $quantities, $ageConfirmed): array {
            $locked = $this->lockOrder((string) $order->getKey());

            if ($locked === null || $locked->status !== OrderStatus::Paid) {
                throw HandoverRefusedException::orderNotPaid();
            }

            $lines = OrderLine::withoutBrandScope()
                ->where('order_id', $locked->getKey())
                ->whereKey(array_keys($quantities))
                ->orderBy('position')
                ->lockForUpdate()
                ->get();

            if ($lines->count() !== count($quantities)) {
                throw HandoverRefusedException::notOfOrder();
            }

            $credited = CreditNoteLine::creditedQuantitiesFor(
                $locked->brand_id,
                array_values($lines->map(static fn (OrderLine $line): string => (string) $line->getKey())->all()),
            );

            foreach ($lines as $line) {
                $this->guardLine($line, $quantities[(string) $line->getKey()], (int) ($credited[(string) $line->getKey()] ?? 0));
            }

            $this->guardAge(array_values($lines->all()), $ageConfirmed);

            $handed = [];

            foreach ($lines as $line) {
                $handed[] = $this->handOver(
                    $line,
                    $quantities[(string) $line->getKey()],
                    (int) ($credited[(string) $line->getKey()] ?? 0),
                    $ageConfirmed,
                );
            }

            return $handed;
        });
    }

    private function guardLine(OrderLine $line, int $quantity, int $credited): void
    {
        if ($line->fulfillment_status === null) {
            throw HandoverRefusedException::nothingToHandOver();
        }

        $left = max(0, $line->quantity - $credited - $line->handed_over_quantity);

        if ($left === 0) {
            // Gone to the collector, or credited back by a refund.
            throw $line->handed_over_quantity > 0
                ? HandoverRefusedException::alreadyHandedOver()
                : HandoverRefusedException::nothingToHandOver();
        }

        if ($quantity > $left) {
            throw HandoverRefusedException::tooMany($line->label, $left);
        }
    }

    /**
     * D-COM-33: the highest age any of the lines asks for must be confirmed.
     * The mark is the product's as it stands now — the check is on the person
     * collecting today, by today's rule.
     *
     * @param  list<OrderLine>  $lines
     */
    private function guardAge(array $lines, bool $ageConfirmed): void
    {
        if ($ageConfirmed) {
            return;
        }

        $variantIds = array_values(array_filter(array_map(static fn (OrderLine $line): ?string => $line->settles_ref, $lines)));

        $ages = ProductVariant::withoutBrandScope()
            ->whereKey($variantIds)
            ->with(['product' => static fn ($products) => $products->withoutGlobalScope(BrandScope::class)])
            ->get()
            ->map(static fn (ProductVariant $variant): ?int => $variant->product?->age_restriction->minimumAge())
            ->filter();

        if ($ages->isNotEmpty()) {
            throw HandoverRefusedException::ageNotConfirmed((int) $ages->max());
        }
    }

    private function handOver(OrderLine $line, int $quantity, int $credited, bool $ageConfirmed): OrderLine
    {
        $handedOver = $line->handed_over_quantity + $quantity;
        $completed = $handedOver + $credited >= $line->quantity;

        $line->forceFill([
            'handed_over_quantity' => $handedOver,
            'fulfillment_status' => $completed ? FulfillmentStatus::HandedOver : FulfillmentStatus::Prepared,
            'prepared_at' => $line->prepared_at ?? now(),
            'handed_over_at' => now(),
        ])->save();

        AfterCommit::dispatch(new OrderLineHandedOver(
            orderLineId: (string) $line->getKey(),
            orderId: $line->order_id,
            brandId: $line->brand_id,
            quantity: $quantity,
            handedOverQuantity: $handedOver,
            lineQuantity: $line->quantity,
            completed: $completed,
            ageConfirmed: $ageConfirmed,
            handedOverAt: now()->toIso8601String(),
        ));

        return $line;
    }
}

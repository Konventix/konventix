<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Coupons\CouponAllocation;
use Konventix\Commerce\Coupons\CouponPricing;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Exceptions\CouponRefusedException;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use LogicException;

/**
 * Reserves the codes an order is priced with (spec §7): the use is taken at
 * placement, under lock, so the last use goes to exactly one buyer.
 *
 * **Lock order.** Every `coupons` row the order touches, in key order, then
 * every `coupon_codes` row, in key order — always that way round, as the
 * quota locks are ordered (#233), so two checkouts sharing coupons can never
 * hold each other's next lock. Then the `reserved` + `spent` redemptions are
 * counted again — the confirm page's count is a preview, this one decides —
 * and a limit hit now throws `CouponRefusedException`, rolling back the
 * caller's transaction: no order, no charge.
 *
 * Called with `->handle()` from inside `PlaceOrderFromCart::placeOrder()`'s
 * transaction (and, in Task 9, `PlaceOrderFromSettlementRequest`'s), after
 * the order lines exist and before `OrderPlaced` — the confirmation mail
 * reads the allowances this writes. Its own `DB::transaction` is a savepoint
 * there and a real transaction for a direct call.
 *
 * **What it writes.** One `reserved` redemption per code (amount from
 * `CouponPricing::discountNetForCoupon()`), one `order_line_discounts` row per
 * coupon and line it lands on, and each line's `discount_net`. The gross of
 * an allowance is its net at the line's rate, and the last allowance on a
 * line takes the rest, so a line's allowances sum to exactly its list gross
 * minus its `line_gross` — the "subtotal, one row per code, total" block on
 * every surface adds up to the cent.
 *
 * Idempotent per order: an order that already holds counting redemptions
 * gets them back.
 */
final class ReserveCouponRedemptions implements AuthorizesRows, AuthorizingAction
{
    use ChecksPayer;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $order = $arguments[0] ?? null;

        return $order instanceof Order && $this->mayActAsPayer($actor, (string) $order->payer_user_id);
    }

    public function __construct(private readonly TaxCalculator $taxCalculator) {}

    /**
     * @param  list<CouponCode>  $codes  in the order they were applied
     * @param  array<string, string>  $orderLineIdsByKey  `PricedLine::$key` => `order_lines.id`
     * @return list<CouponRedemption>
     *
     * @throws CouponRefusedException
     */
    public function handle(Order $order, CouponPricing $pricing, array $codes, array $orderLineIdsByKey): array
    {
        if ($codes === []) {
            return [];
        }

        return DB::transaction(function () use ($order, $pricing, $codes, $orderLineIdsByKey): array {
            $existing = CouponRedemption::withoutBrandScope()
                ->where('brand_id', $order->brand_id)
                ->where('order_id', $order->getKey())
                ->counting()
                ->get();

            if ($existing->isNotEmpty()) {
                return array_values($existing->all());
            }

            $couponIds = array_values(array_unique(array_map(static fn (CouponCode $code): string => (string) $code->coupon_id, $codes)));

            if (count($couponIds) !== count($codes)) {
                throw new LogicException('Two applied codes of one coupon reached placement; ApplyCouponCode stores one code per coupon.');
            }

            /** @var Collection<string, Coupon> $coupons */
            $coupons = Coupon::withoutBrandScope()
                ->where('brand_id', $order->brand_id)
                ->whereIn('id', $couponIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var Collection<string, CouponCode> $lockedCodes */
            $lockedCodes = CouponCode::withoutBrandScope()
                ->where('brand_id', $order->brand_id)
                ->whereIn('id', array_map(static fn (CouponCode $code): string => (string) $code->getKey(), $codes))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($codes as $code) {
                $coupon = $coupons->get($code->coupon_id);
                $locked = $lockedCodes->get($code->getKey());

                if ($coupon === null || $locked === null) {
                    throw new CouponRefusedException((string) $code->code, CouponRefusal::Unknown);
                }

                $this->guardUses($coupon, $locked, (string) $order->payer_user_id);
            }

            /** @var Collection<string, OrderLine> $lines */
            $lines = OrderLine::withoutBrandScope()
                ->where('order_id', $order->getKey())
                ->get()
                ->keyBy('id');

            $grossShares = $this->grossShares($pricing, $lines, $orderLineIdsByKey);
            $redemptions = [];

            foreach ($codes as $code) {
                /** @var list<CouponAllocation> $allocations */
                $allocations = array_values(array_filter(
                    $pricing->allocations,
                    static fn (CouponAllocation $allocation): bool => $allocation->couponId === (string) $code->coupon_id
                        && bccomp($allocation->discountNet, '0', 2) === 1,
                ));

                $gross = '0.00';

                foreach ($allocations as $allocation) {
                    $gross = bcadd($gross, $grossShares[$allocation->couponId.'|'.$allocation->lineKey], 2);
                }

                $redemption = new CouponRedemption;
                $redemption->forceFill([
                    'brand_id' => $order->brand_id,
                    'coupon_id' => $code->coupon_id,
                    'coupon_code_id' => $code->getKey(),
                    'payer_user_id' => $order->payer_user_id,
                    'state' => CouponRedemptionState::Reserved,
                    'order_id' => $order->getKey(),
                    'registration_id' => null,
                    'waitlist_entry_id' => null,
                    'discount_net' => $pricing->discountNetForCoupon((string) $code->coupon_id),
                    'discount_gross' => $gross,
                    'currency' => $order->currency,
                ])->save();

                foreach ($allocations as $allocation) {
                    $row = new OrderLineDiscount;
                    $row->forceFill([
                        'brand_id' => $order->brand_id,
                        'order_line_id' => $orderLineIdsByKey[$allocation->lineKey],
                        'coupon_redemption_id' => $redemption->getKey(),
                        'discount_net' => $allocation->discountNet,
                        'discount_gross' => $grossShares[$allocation->couponId.'|'.$allocation->lineKey],
                    ])->save();
                }

                $redemptions[] = $redemption;
            }

            foreach ($orderLineIdsByKey as $key => $orderLineId) {
                $lines->get($orderLineId)?->forceFill(['discount_net' => $pricing->discountNetFor((string) $key)])->save();
            }

            return $redemptions;
        });
    }

    /**
     * The count that decides (spec §7): `reserved` and `spent` both hold a
     * use. A switched-off coupon or code is refused here too — the switch may
     * have been thrown after the confirm page rendered.
     */
    private function guardUses(Coupon $coupon, CouponCode $code, string $payerUserId): void
    {
        if ($coupon->disabled_at !== null || $coupon->archived_at !== null || $code->disabled_at !== null) {
            throw new CouponRefusedException((string) $code->code, CouponRefusal::Disabled);
        }

        $counting = static fn () => CouponRedemption::withoutBrandScope()
            ->where('brand_id', $coupon->brand_id)
            ->counting();

        if ($coupon->max_uses !== null && $counting()->where('coupon_id', $coupon->getKey())->count() >= (int) $coupon->max_uses) {
            throw new CouponRefusedException((string) $code->code, CouponRefusal::Exhausted);
        }

        if ($code->max_uses !== null && $counting()->where('coupon_code_id', $code->getKey())->count() >= (int) $code->max_uses) {
            throw new CouponRefusedException((string) $code->code, CouponRefusal::Exhausted);
        }

        if ($coupon->max_uses_per_person !== null && $payerUserId !== ''
            && $counting()->where('coupon_id', $coupon->getKey())->where('payer_user_id', $payerUserId)->count() >= (int) $coupon->max_uses_per_person) {
            throw new CouponRefusedException((string) $code->code, CouponRefusal::PerPersonExhausted);
        }
    }

    /**
     * The gross of each allowance, keyed `couponId|lineKey`: its net at the
     * line's snapshotted rate, rounded half-up, and the last allowance on a
     * line takes the rest of `list gross − line_gross`. The line's own
     * `line_gross` is already the discounted one (TaxCalculator, Task 2).
     *
     * @param  Collection<string, OrderLine>  $lines
     * @param  array<string, string>  $orderLineIdsByKey
     * @return array<string, numeric-string>
     */
    private function grossShares(CouponPricing $pricing, Collection $lines, array $orderLineIdsByKey): array
    {
        $shares = [];

        foreach ($pricing->allocations as $allocation) {
            if (! isset($orderLineIdsByKey[$allocation->lineKey])) {
                throw new LogicException("Coupon pricing names line [{$allocation->lineKey}], which this order does not have.");
            }
        }

        foreach ($orderLineIdsByKey as $key => $orderLineId) {
            $line = $lines->get($orderLineId) ?? throw new LogicException("Order line [{$orderLineId}] is not on this order.");

            /** @var list<CouponAllocation> $onLine */
            $onLine = array_values(array_filter(
                $pricing->allocations,
                static fn (CouponAllocation $allocation): bool => $allocation->lineKey === (string) $key
                    && bccomp($allocation->discountNet, '0', 2) === 1,
            ));

            if ($onLine === []) {
                continue;
            }

            $listGross = $this->taxCalculator->lineAtRate(
                label: $line->label,
                quantity: $line->quantity,
                unitAmountNet: (string) $line->unit_amount_net,
                taxClass: $line->tax_class,
                taxRate: (string) $line->tax_rate,
            )->lineGross;

            $remaining = bcsub($listGross, (string) $line->line_gross, 2);
            $factor = bcadd('1', bcdiv((string) $line->tax_rate, '100', TaxCalculator::SCALE), TaxCalculator::SCALE);
            $last = count($onLine) - 1;

            foreach ($onLine as $index => $allocation) {
                $share = $index === $last
                    ? $remaining
                    : bcround(bcmul($allocation->discountNet, $factor, TaxCalculator::SCALE), 2);

                $shares[$allocation->couponId.'|'.$key] = $share;
                $remaining = bcsub($remaining, $share, 2);
            }
        }

        return $shares;
    }
}

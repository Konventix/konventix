<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Illuminate\Database\Eloquent\Model;

/**
 * Every allowance on an order's lines, in redemption order — what Stripe,
 * the documents, the mails and the order pages print (spec §11: list price,
 * one row per code, total). A released redemption's allowance stays here:
 * the order was charged at the discounted price whatever happened to the
 * use afterwards.
 */
final readonly class OrderDiscounts
{
    /**
     * @param  list<LineDiscount>  $discounts
     */
    public function __construct(public array $discounts) {}

    /**
     * Rows of `LineDiscounts::rowsQuery()`: `order_line_id`,
     * `coupon_redemption_id`, `code`, `discount_net`, `discount_gross`.
     *
     * @param  iterable<Model>  $rows
     */
    public static function ofRows(iterable $rows): self
    {
        $discounts = [];

        foreach ($rows as $row) {
            $discounts[] = new LineDiscount(
                orderLineId: (string) $row->getAttribute('order_line_id'),
                redemptionId: (string) $row->getAttribute('coupon_redemption_id'),
                code: (string) $row->getAttribute('code'),
                discountNet: bcadd(self::decimal($row->getAttribute('discount_net')), '0', 2),
                discountGross: bcadd(self::decimal($row->getAttribute('discount_gross')), '0', 2),
            );
        }

        return new self($discounts);
    }

    /**
     * @return numeric-string
     */
    private static function decimal(mixed $value): string
    {
        return is_numeric($value) ? (string) $value : '0';
    }

    public function isEmpty(): bool
    {
        return $this->discounts === [];
    }

    /**
     * @return list<LineDiscount>
     */
    public function forLine(string $orderLineId): array
    {
        return array_values(array_filter(
            $this->discounts,
            static fn (LineDiscount $discount): bool => $discount->orderLineId === $orderLineId,
        ));
    }

    /**
     * The gross a line's allowances took off its list price.
     *
     * @return numeric-string
     */
    public function grossForLine(string $orderLineId): string
    {
        $sum = '0.00';

        foreach ($this->forLine($orderLineId) as $discount) {
            $sum = bcadd($sum, $discount->discountGross, 2);
        }

        return $sum;
    }

    /**
     * @return array<string, list<string>>
     */
    public function codesByLine(): array
    {
        $codes = [];

        foreach ($this->discounts as $discount) {
            $codes[$discount->orderLineId][] = $discount->code;
        }

        return array_map(static fn (array $list): array => array_values(array_unique($list)), $codes);
    }

    /**
     * One row per code, summed across lines (spec §11's totals block).
     *
     * @return list<array{code: string, discountNet: string, discountGross: string}>
     */
    public function perCode(): array
    {
        $rows = [];

        foreach ($this->discounts as $discount) {
            $row = $rows[$discount->code] ?? ['code' => $discount->code, 'discountNet' => '0.00', 'discountGross' => '0.00'];
            $row['discountNet'] = bcadd($row['discountNet'], $discount->discountNet, 2);
            $row['discountGross'] = bcadd($row['discountGross'], $discount->discountGross, 2);
            $rows[$discount->code] = $row;
        }

        return array_values($rows);
    }

    /**
     * @return numeric-string
     */
    public function totalGross(): string
    {
        $sum = '0.00';

        foreach ($this->discounts as $discount) {
            $sum = bcadd($sum, $discount->discountGross, 2);
        }

        return $sum;
    }
}

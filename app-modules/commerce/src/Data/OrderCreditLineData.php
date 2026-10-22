<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Coupons\LineDiscount;
use Konventix\Commerce\Models\OrderLine;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One order line as the console's order page shows it (ADR-0009), including
 * what is left of it to credit (#7, D-0.8.2-1).
 *
 * `creditedQuantity` is the sum of this line's units across every credit
 * note already issued against the order — `credit_note_lines`, the ledger
 * the per-line guard reads. `remainingQuantity` is what the refund dialog's
 * number input may be set to, and a line at zero is shown as fully credited
 * rather than hidden: an operator asking "why can I not credit this?"
 * deserves the answer on the page.
 *
 * The client never computes money from these. It posts lines and
 * quantities; the server resolves them through `ResolveCreditNoteLines`, so
 * a browser cannot round differently from the Gutschrift — and an operator
 * cannot be shown a total that the document then contradicts.
 */
#[TypeScript]
final class OrderCreditLineData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly int $quantity,
        public readonly string $unitAmountNet,
        public readonly string $taxRate,
        public readonly string $lineNet,
        public readonly string $lineGross,
        public readonly int $creditedQuantity,
        public readonly int $remainingQuantity,
        /** #190: units of a product line an operator may still put back into stock — never one handed over (#597); 0 for any other line. */
        public readonly int $stockReleasable = 0,
        /** Spec §11: the line before its coupon allowances. */
        public readonly ?string $listGross = null,
        /** @var list<array{code: string, discountNet: string, discountGross: string}> */
        public readonly array $discounts = [],
        /** `product`, `registration`, `deposit` (D-COM-26) or null: what the line settles. */
        public readonly ?string $kind = null,
        /** D-COM-26: a product line sold with a deposit line, which a refund of the goods takes along. */
        public readonly bool $hasDeposit = false,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     *
     * @param  list<LineDiscount>  $discounts
     */
    public static function ofLine(OrderLine $line, int $creditedQuantity, array $discounts = [], bool $hasDeposit = false): self
    {
        $discountGross = array_reduce(
            $discounts,
            static fn (string $sum, LineDiscount $discount): string => bcadd($sum, $discount->discountGross, 2),
            '0.00',
        );

        return new self(
            id: $line->getKey(),
            label: $line->label,
            quantity: $line->quantity,
            unitAmountNet: (string) $line->unit_amount_net,
            taxRate: (string) $line->tax_rate,
            lineNet: (string) $line->line_net,
            lineGross: (string) $line->line_gross,
            creditedQuantity: $creditedQuantity,
            remainingQuantity: max(0, $line->quantity - $creditedQuantity),
            stockReleasable: $line->settles_kind === 'product' ? $line->stockReleasable() : 0,
            listGross: bcadd((string) $line->line_gross, $discountGross, 2),
            discounts: array_map(static fn (LineDiscount $discount): array => [
                'code' => $discount->code,
                'discountNet' => $discount->discountNet,
                'discountGross' => $discount->discountGross,
            ], $discounts),
            kind: $line->settles_kind,
            hasDeposit: $hasDeposit,
        );
    }
}

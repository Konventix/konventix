<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\CartLine;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of the cart page (ADR-0047, Task 11). `lineGross` is a
 * *preview* — the tax-inclusive amount `TaxCalculator::calculate()`
 * computes against the whole cart at render time, not a value stored on
 * the line itself (`CartLine` only snapshots `unit_amount_net`); checkout
 * recomputes it for real onto the order.
 *
 * `unitAmountGross` is the per-unit end price PAngV asks for (#3),
 * derived from `lineGross` rather than calculated a second time: the line
 * total is the authoritative figure — it is what the order snapshots — so
 * the "each" figure is read off it rather than computed beside it, where a
 * second rounding could disagree with the total in the same row.
 *
 * It is the closest per-unit figure to that total, not a factor of it: at
 * 10.01 net and quantity 3 the line is 35.74 gross and this reads 11.91,
 * which multiplies back to 35.73. One cent, on a figure nobody is asked to
 * multiply, and the authoritative number is the one printed beside it.
 *
 * `canChangeQuantity` is `false` for a registration line
 * (`ChangeCartLineQuantity` refuses those) so the page never renders
 * quantity controls it cannot use. `maxQuantity` is the product variant's
 * remaining stock *plus* what this line already holds — the ceiling a
 * quantity increase may reach, not the remaining stock alone — and is
 * `null` for a registration line, which has no stock of its own.
 *
 * `url` is where the label links (bugfix round 2026-09-21, Task 17b): the
 * registration's own page for a registration line, the shop product page
 * for a product line whose product is still published
 * (`Cart\ProductPageUrls`), null otherwise — resolved by the controller,
 * which already holds the variants, and rendered as plain text when null.
 *
 * F5a: `ageRestriction` is the product's youth-protection mark on a product
 * line (null on every other row), `preOrderClosed` whether that product's
 * pre-order deadline has passed since the line was added (D-COM-33) — the
 * page marks the line, and the checkout will refuse it. A **deposit row**
 * (D-COM-26, `ofDeposit()`) has `kind = 'deposit'`, an id that is its goods
 * line's id plus `:deposit`, and no controls: it is derived from the goods
 * line on every render, so it follows its quantity and its removal.
 */
#[TypeScript]
final class CartLineData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $label,
        public readonly int $quantity,
        public readonly string $unitAmountNet,
        public readonly string $unitAmountGross,
        public readonly string $lineGross,
        public readonly bool $canChangeQuantity,
        public readonly ?int $maxQuantity,
        public readonly ?string $url,
        public readonly ?AgeRestriction $ageRestriction = null,
        public readonly bool $preOrderClosed = false,
    ) {}

    public static function ofLine(
        CartLine $line,
        string $lineGross,
        ?int $maxQuantity,
        ?string $url = null,
        ?AgeRestriction $ageRestriction = null,
        bool $preOrderClosed = false,
    ): self {
        return new self(
            id: $line->getKey(),
            kind: $line->kind->value,
            label: $line->label,
            quantity: $line->quantity,
            unitAmountNet: $line->unit_amount_net,
            unitAmountGross: bcround(bcdiv($lineGross, (string) max(1, $line->quantity), 4), 2),
            lineGross: $lineGross,
            canChangeQuantity: $line->kind === CartLineKind::Product,
            maxQuantity: $maxQuantity,
            url: $url,
            ageRestriction: $ageRestriction,
            preOrderClosed: $preOrderClosed,
        );
    }

    /**
     * The deposit row of a product line (D-COM-26): same quantity, no
     * controls, the amounts of its calculated deposit line
     * (`PricedCart::depositLineFor()`). The deposit is entered gross
     * (D-COM-34), so the line's gross is quantity × the deposit and
     * `unitAmountGross` reads the deposit back exactly; `unitAmountNet` is
     * the closest net per unit the calculator took out of it.
     */
    public static function ofDeposit(CartLine $line, CalculatedLineData $deposit): self
    {
        return new self(
            id: $line->getKey().':deposit',
            kind: 'deposit',
            label: $line->depositLabel(),
            quantity: $line->quantity,
            unitAmountNet: $deposit->unitAmountNet,
            unitAmountGross: bcround(bcdiv($deposit->lineGross, (string) max(1, $line->quantity), 4), 2),
            lineGross: $deposit->lineGross,
            canChangeQuantity: false,
            maxQuantity: null,
            url: null,
        );
    }
}

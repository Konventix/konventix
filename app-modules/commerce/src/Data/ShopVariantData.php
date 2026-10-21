<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\ProductVariant;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One purchasable line of a shop product, as a visitor sees it (ADR-0047,
 * Task 8) — the price the variant actually sells at
 * ({@see ProductVariant::effectiveUnitAmountNet()}, which falls back to the
 * product's own price when the variant carries no override) and what is
 * left of it. The add-to-cart form (Task 11) reads `remaining` to know
 * which options in its variant `<select>` to disable.
 *
 * `unitAmountGross` is the PAngV end price (#3), computed for the whole
 * product in one `TaxCalculator` pass and handed in here — never derived
 * in the browser, and never a second calculation that could disagree with
 * the cart's or the invoice's.
 *
 * `depositNet`/`depositGross` (F5a, D-COM-26) are the variant's effective
 * deposit per unit — its own over the product's — or null for none; the
 * buyer is told it is charged on top, as its own line in the cart. The gross
 * is what the operator entered (D-COM-34), the net what it contains, both
 * from the product's one calculator pass.
 */
#[TypeScript]
final class ShopVariantData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $label,
        public readonly string $unitAmountNet,
        public readonly string $unitAmountGross,
        public readonly int $remaining,
        public readonly ?string $depositNet = null,
        public readonly ?string $depositGross = null,
    ) {}

    /**
     * @param  numeric-string|null  $depositNet  the net the deposit contains, when the variant carries one
     * @param  numeric-string|null  $depositGross  the deposit's end price, when the variant carries one
     */
    public static function ofModel(ProductVariant $variant, string $unitAmountGross, ?string $depositNet = null, ?string $depositGross = null): self
    {
        return new self(
            id: $variant->getKey(),
            label: $variant->label,
            unitAmountNet: $variant->effectiveUnitAmountNet(),
            unitAmountGross: $unitAmountGross,
            remaining: $variant->remaining(),
            depositNet: $depositNet,
            depositGross: $depositGross,
        );
    }
}

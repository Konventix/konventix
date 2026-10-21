<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\PriceDisplay;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Fulfillment\PickupPointResolution;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Tax\TaxCalculator;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A shop product as a visitor sees it (ADR-0047, Task 8) — shared between
 * the listing (`/shop`) and the product page (`/shop/{slug}`) rather than
 * split the way the admin console splits `ProductRowData`/`ProductData`:
 * both public screens show the same shape, the listing simply renders less
 * of it.
 *
 * `imageUrl` arrives pre-resolved because Commerce may not import
 * Platform's `MediaItem` (ArchitectureTest) — the caller resolves it
 * through `MediaLibrary::urlFor()` first, the same boundary
 * `ProductAdminController` already respects.
 *
 * `unitAmountGross` is the PAngV end price #3 asks for: the *server*
 * computes it, through the same `TaxCalculator` the cart preview and the
 * invoice run through, so the three can only ever agree. It is carried
 * beside the net amount rather than replacing it because `priceDisplay`
 * decides which of the two a given brand shows — a B2B shop legitimately
 * shows net, and the page then has to label it.
 *
 * The whole product costs one calculator pass: the product's own price
 * and every variant's effective price go in as lines of one calculation,
 * all under the product's declared tax class (a variant overrides the
 * price, never the class).
 *
 * `smallBusinessScheme` is the resolved `TaxTreatment` reduced to the one
 * fact a price label needs (#244): whether the operator's §19 UStG election
 * applies, in which case neither "incl. VAT" nor "excl. VAT" is true and
 * the page owes the statutory note instead. It travels with the priced
 * product rather than as a page prop beside it, so the landing card, the
 * listing and the product page cannot disagree — and it is the treatment,
 * not `unitAmountGross === unitAmountNet`, because a zero rate is an amount
 * and the election is a status.
 *
 * F5a (D-COM-26, D-COM-33): `depositGross` is the product's deposit per unit
 * as the operator entered it (VAT included, D-COM-34) and `depositNet` the
 * net it contains — what a net-displayed shop shows; both null for none.
 * `category` is the heading the shop groups under
 * (null for an uncategorised product), `ageRestriction` the youth-protection
 * mark, `preOrderDeadlineAt` the effective deadline — the product's own, else
 * its category's default — as an ISO-8601 instant, and `preOrderClosed`
 * whether it has passed. The deadline is cached with the product; the flag is
 * not (`ShopProductCache::withLiveStock()` recomputes it for every response),
 * so a deadline that passes is never shown as open for the cache's lifetime.
 *
 * F5b (D-COM-21, D-COM-25, ADR-0087): `fulfillmentType` says how the goods
 * reach the buyer; for `pickup_at_event` `pickupPointName` is the event's one
 * pickup point and `pickupPointMissing` says the event has none (or several)
 * — the shop then shows the product but no buy button. Both are part of the
 * cached snapshot: Commerce's station projection bumps the shop scope
 * whenever a station changes (`ProjectEventStation`). Where `pickup` is
 * collected is the operator's address, a page prop beside the products
 * (`ShopController`), not a field repeated on each.
 *
 * `$product->variants` must be eager-loaded before this runs:
 * `Product::isSoldOut()` and the variant list both read the loaded
 * relation, and an unloaded one would N+1 across every product on the
 * listing.
 */
#[TypeScript]
final class ShopProductData extends Data
{
    /**
     * @param  list<ShopVariantData>  $variants
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly ?string $description,
        public readonly ?string $imageUrl,
        public readonly string $unitAmountNet,
        public readonly string $unitAmountGross,
        public readonly PriceDisplay $priceDisplay,
        public readonly bool $smallBusinessScheme,
        public readonly bool $soldOut,
        public readonly array $variants,
        public readonly ?ShopCategoryData $category = null,
        public readonly AgeRestriction $ageRestriction = AgeRestriction::None,
        public readonly ?string $preOrderDeadlineAt = null,
        public readonly bool $preOrderClosed = false,
        public readonly ?string $depositNet = null,
        public readonly ?string $depositGross = null,
        public readonly FulfillmentType $fulfillmentType = FulfillmentType::None,
        public readonly ?string $pickupPointName = null,
        public readonly bool $pickupPointMissing = false,
    ) {}

    /**
     * @param  bool  $operatorSmallBusinessScheme  the operator's §19 UStG
     *                                             election (ADR-0030), which zeroes VAT for every buyer — resolved by
     *                                             the caller through Platform's `OperatorSettings`, never read here.
     * @param  PickupPointResolution|null  $pickupPoint  for a `pickup_at_event` product, its event's pickup point (F5b); null reads as none
     */
    public static function ofModel(
        Product $product,
        ?string $imageUrl,
        TaxCalculator $taxCalculator,
        bool $operatorSmallBusinessScheme,
        ?PickupPointResolution $pickupPoint = null,
    ): self {
        // `ShopVariantData::ofModel()` reads `effectiveUnitAmountNet()`,
        // which falls back to `$variant->product->unit_amount_net` for a
        // variant with no price override of its own — the common case. The
        // caller only ever eager-loads `variants`, not the reverse
        // `variants.product`, so the relation is set back here rather than
        // left to strict mode's lazy-load guard (`Model::shouldBeStrict()`)
        // to reject it.
        $product->variants->each(fn (ProductVariant $variant): ProductVariant => $variant->setRelation('product', $product));

        // The heading (F5a): the shop eager-loads it; any other caller (the
        // event landing card) gets the one read here, never a lazy-load
        // violation.
        if ($product->category_id !== null) {
            $product->loadMissing('category');
        }

        // One pass over the product's own price plus every variant's, in
        // that order: line 0 is the product, line n+1 is variant n. No
        // billing party exists on a public shop page — a visitor is a
        // consumer until a checkout says otherwise (ADR-0030) — so reverse
        // charge cannot apply here and only the §19 election can move the
        // rate.
        $variants = array_values($product->variants->all());

        // The deposits (D-COM-26) join the same pass behind the prices, at the
        // product's tax class: the product's own, then each variant's
        // effective one, only where there is one. They are entered gross
        // (D-COM-34): the calculator hands the gross back as entered and
        // takes the net out of it.
        $depositGrosses = array_filter([
            'product' => self::positiveOrNull($product->deposit_gross),
            ...array_map(fn (ProductVariant $variant): ?string => $variant->effectiveDepositGross(), $variants),
        ], static fn (?string $gross): bool => $gross !== null);

        $calculation = $taxCalculator->calculate(
            lines: [
                ...array_map(fn (string $unitAmountNet): array => [
                    'label' => $product->name,
                    'quantity' => 1,
                    'unit_amount_net' => $unitAmountNet,
                    'tax_class' => $product->tax_class->value,
                ], [
                    $product->unit_amount_net,
                    ...array_map(
                        fn (ProductVariant $variant): string => $variant->effectiveUnitAmountNet(),
                        $variants,
                    ),
                ]),
                ...array_map(fn (string $unitAmountGross): array => [
                    'label' => $product->name,
                    'quantity' => 1,
                    'unit_amount_gross' => $unitAmountGross,
                    'tax_class' => $product->tax_class->value,
                ], array_values($depositGrosses)),
            ],
            operatorSmallBusinessScheme: $operatorSmallBusinessScheme,
            billingVatId: null,
            billingCountryCode: null,
        );

        // Where each deposit landed in the calculation: after the product's
        // price and the variants' prices, in the order of `$depositGrosses`.
        /** @var array<int|string, array{net: numeric-string, gross: numeric-string}> $deposits */
        $deposits = [];
        $next = 1 + count($variants);

        foreach (array_keys($depositGrosses) as $key) {
            $line = $calculation->lines[$next++];
            $deposits[$key] = ['net' => $line->lineNet, 'gross' => $line->lineGross];
        }

        $deadline = $product->preOrderDeadline();

        return new self(
            id: $product->getKey(),
            name: $product->name,
            slug: $product->slug,
            description: $product->description,
            imageUrl: $imageUrl,
            unitAmountNet: $product->unit_amount_net,
            unitAmountGross: $calculation->lines[0]->lineGross,
            priceDisplay: $product->price_display,
            smallBusinessScheme: $calculation->treatment === TaxTreatment::SmallBusiness,
            soldOut: $product->isSoldOut(),
            variants: array_map(
                fn (ProductVariant $variant, int $index): ShopVariantData => ShopVariantData::ofModel(
                    $variant,
                    $calculation->lines[$index + 1]->lineGross,
                    $deposits[$index]['net'] ?? null,
                    $deposits[$index]['gross'] ?? null,
                ),
                $variants,
                array_keys($variants),
            ),
            category: $product->category_id === null ? null : ($product->category === null ? null : ShopCategoryData::ofModel($product->category)),
            ageRestriction: $product->age_restriction,
            preOrderDeadlineAt: $deadline?->toIso8601String(),
            preOrderClosed: $product->preOrderClosed(),
            depositNet: $deposits['product']['net'] ?? null,
            depositGross: $deposits['product']['gross'] ?? null,
            fulfillmentType: $product->fulfillment_type,
            pickupPointName: $product->fulfillment_type->needsEvent() ? $pickupPoint?->name() : null,
            pickupPointMissing: $product->fulfillment_type->needsEvent() && ($pickupPoint === null || ! $pickupPoint->isResolved()),
        );
    }

    /**
     * @param  numeric-string|null  $amount
     * @return numeric-string|null
     */
    private static function positiveOrNull(?string $amount): ?string
    {
        return $amount === null || bccomp($amount, '0', 2) <= 0 ? null : $amount;
    }
}

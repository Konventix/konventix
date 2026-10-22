<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Commerce\Actions\RemoveCouponCode;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Tax\GermanVat;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * The cart's price, coupons included (ADR-0079, spec §5–§6) — the one
 * answer the cart page, the confirm step and (Task 5) the checkout
 * placement all read, so the buyer is never charged a figure no page
 * showed.
 *
 * 1. The live lines become `PricedLine`s. A product line's subject is its
 *    variant, the variant's product and that product's event; a
 *    registration line's is the event and type in the settlement request's
 *    `binding_context` (R2: `registration_type_ids[0]`) — the bag
 *    `PlaceRegistrationLineInCart` stores as opaque, read here for
 *    targeting only. Every cart line is gross-displayed (R8); the rate is
 *    the one `TaxCalculator::calculate()` resolves for the same treatment.
 * 2. The list-price calculation gives the subtotal, which is also what a
 *    coupon's minimum order is compared with (rule 7).
 * 3. The applied codes are re-validated in the order they were applied;
 *    each valid one joins the "already applied" set the next is checked
 *    against. One that went invalid is removed — through `RemoveCouponCode`
 *    as `commerce:coupons`, so the write stays an Action — and reported
 *    with its reason.
 * 4. `CouponPricer` prices the valid ones; `TaxCalculator` computes the
 *    discounted lines.
 * 5. **Deposit (D-COM-26, D-COM-34).** A product line whose variant carried a
 *    deposit when it was added (`cart_lines.deposit_gross`, per unit, VAT
 *    included) adds one more calculator line after all goods lines —
 *    "Deposit — <item>", the same quantity, the goods' tax class — entered
 *    gross, so the calculator charges exactly quantity × deposit and takes
 *    net and tax out of that total. The deposit is never a `PricedLine`: no
 *    coupon can discount it and it does not count towards a coupon's minimum
 *    order; it is part of the subtotal and the total. Derived from the line
 *    each time, so it can never drift from the quantity — no second cart row
 *    to keep in step, no second thing to soft-remove, restore or expire.
 *
 * Not an Action (R10): it reads, and its one write is dispatched.
 */
final class CartPricing
{
    public function __construct(
        private readonly TaxCalculator $taxCalculator,
        private readonly CouponPricer $pricer,
        private readonly ValidateCouponCode $validator,
        private readonly OperatorSettings $operatorSettings,
        private readonly ActionDispatcher $dispatcher,
    ) {}

    /**
     * @param  Collection<int, CartLine>|null  $liveLines  the cart's live lines when the caller has them (A6)
     * @param  Collection<string, ProductVariant>|null  $variants  the product lines' variants keyed by id; with `product` loaded they spare the variant and product reads
     */
    public function price(Cart $cart, ?string $billingVatId = null, ?string $billingCountryCode = null, ?Collection $liveLines = null, ?Collection $variants = null): PricedCart
    {
        $brandId = (string) $cart->brand_id;
        $smallBusiness = $this->operatorSettings->sellerForBrand($brandId)->smallBusinessScheme;
        $treatment = GermanVat::treatmentFor($smallBusiness, $billingVatId, $billingCountryCode);

        $cartLines = ($liveLines ?? $cart->lines()->get())->values();
        $lines = $this->pricedLines($brandId, $cartLines, $treatment, $variants);
        $deposits = $this->depositLines($cartLines);

        $list = $this->taxCalculator->calculate([...$this->calculatorLines($cartLines, null), ...$deposits['calculator']], $smallBusiness, $billingVatId, $billingCountryCode);

        // A coupon's minimum order is a question about the goods: the deposit
        // is neither discounted nor counted towards it.
        $goodsGross = '0.00';

        foreach ($lines as $index => $line) {
            $goodsGross = bcadd($goodsGross, $list->lines[$index]->lineGross, 2);
        }

        [$codes, $coupons, $dropped] = $this->validCodes($cart, $lines, $goodsGross);

        $pricing = $this->pricer->price($lines, $coupons);
        $calculation = $this->taxCalculator->calculate([...$this->calculatorLines($cartLines, $pricing), ...$deposits['calculator']], $smallBusiness, $billingVatId, $billingCountryCode);

        $listLineGross = [];
        $discountGross = [];

        foreach ($lines as $index => $line) {
            $listGross = $list->lines[$index]->lineGross;
            $listLineGross[$line->key] = $listGross;

            // What the buyer sees go: the line's gross reduction, shared out
            // over its coupons cumulatively (`GrossShares`), so the rows add
            // up to subtotal − total exactly.
            $reduction = bcsub($listGross, $calculation->lines[$index]->lineGross, 2);
            $netByCoupon = [];

            foreach ($pricing->allocations as $allocation) {
                if ($allocation->lineKey === $line->key) {
                    $netByCoupon[$allocation->couponId] = $allocation->discountNet;
                }
            }

            foreach (GrossShares::split($reduction, $netByCoupon) as $couponId => $gross) {
                $discountGross[$couponId][$line->key] = $gross;
            }
        }

        // The deposit lines sit after the goods in `$calculation->lines`, in
        // the order `$deposits['keys']` names them.
        $depositGross = [];

        foreach ($deposits['keys'] as $offset => $cartLineId) {
            $depositGross[$cartLineId] = $calculation->lines[count($lines) + $offset]->lineGross;
        }

        return new PricedCart(
            calculation: $calculation,
            pricing: $pricing,
            appliedCodes: $codes,
            dropped: $dropped,
            subtotalGross: $list->totalGross,
            lines: $lines,
            listLineGross: $listLineGross,
            discountGross: $discountGross,
            depositKeys: $deposits['keys'],
            depositGross: $depositGross,
        );
    }

    /**
     * The calculator lines of the deposits (D-COM-26), one per product line
     * that carries one, in cart order — they follow the goods lines in the
     * calculation — and the cart line ids they belong to, in the same order.
     *
     * @param  Collection<int, CartLine>  $cartLines
     * @return array{calculator: list<array{label: string, quantity: int, unit_amount_gross: numeric-string, tax_class: string}>, keys: list<string>}
     */
    private function depositLines(Collection $cartLines): array
    {
        $calculator = [];
        $keys = [];

        foreach ($cartLines as $line) {
            if ($line->kind !== CartLineKind::Product || $line->deposit_gross === null || bccomp($line->deposit_gross, '0', 2) <= 0) {
                continue;
            }

            $calculator[] = [
                'label' => $line->depositLabel(),
                'quantity' => $line->quantity,
                'unit_amount_gross' => (string) $line->deposit_gross,
                'tax_class' => $line->tax_class->value,
            ];
            $keys[] = (string) $line->getKey();
        }

        return ['calculator' => $calculator, 'keys' => $keys];
    }

    /**
     * @param  Collection<int, CartLine>  $cartLines
     * @param  Collection<string, ProductVariant>|null  $suppliedVariants
     * @return list<PricedLine>
     */
    private function pricedLines(string $brandId, Collection $cartLines, TaxTreatment $treatment, ?Collection $suppliedVariants = null): array
    {
        $variants = $suppliedVariants ?? $this->variantsFor($brandId, $cartLines);

        // Supplied variants that carry their product spare the second read;
        // a bare variant (no `product` loaded) falls back to the query.
        $products = $this->loadedProducts($variants) ?? $this->productsFor($brandId, $variants);

        return array_values($cartLines->map(fn (CartLine $line): PricedLine => new PricedLine(
            key: (string) $line->getKey(),
            position: $line->position,
            unitAmountNet: (string) $line->unit_amount_net,
            quantity: $line->quantity,
            taxRate: $treatment === TaxTreatment::Standard ? GermanVat::rateFor($line->tax_class) : '0.00',
            display: 'gross',
            subject: $line->kind === CartLineKind::Product
                ? $this->productSubject($line, $variants, $products)
                : $this->registrationSubject($line),
        ))->all());
    }

    /**
     * @param  Collection<int, CartLine>  $cartLines
     * @return Collection<string, ProductVariant>
     */
    private function variantsFor(string $brandId, Collection $cartLines): Collection
    {
        $variantIds = array_values($cartLines
            ->where('kind', CartLineKind::Product)
            ->map(static fn (CartLine $line): string => (string) $line->ref_id)
            ->all());

        return $variantIds === []
            ? new Collection
            : ProductVariant::withoutBrandScope()->forBrand($brandId)->whereKey($variantIds)->get()->keyBy('id');
    }

    /**
     * The products the variants already carry, or null when any variant
     * comes without its `product` (the caller then reads them).
     *
     * @param  Collection<string, ProductVariant>  $variants
     * @return Collection<string, Product>|null
     */
    private function loadedProducts(Collection $variants): ?Collection
    {
        $products = new Collection;

        foreach ($variants as $variant) {
            if (! $variant->relationLoaded('product')) {
                return null;
            }

            if ($variant->product !== null) {
                $products->put((string) $variant->product->getKey(), $variant->product);
            }
        }

        return $products;
    }

    /**
     * @param  Collection<string, ProductVariant>  $variants
     * @return Collection<string, Product>
     */
    private function productsFor(string $brandId, Collection $variants): Collection
    {
        $productIds = array_values(array_unique($variants->map(static fn (ProductVariant $variant): string => (string) $variant->product_id)->all()));

        return $productIds === []
            ? new Collection
            : Product::withoutBrandScope()->forBrand($brandId)->whereKey($productIds)->get()->keyBy('id');
    }

    /**
     * @param  Collection<string, ProductVariant>  $variants
     * @param  Collection<string, Product>  $products
     */
    private function productSubject(CartLine $line, Collection $variants, Collection $products): CouponSubject
    {
        $variant = $variants->get((string) $line->ref_id);
        $product = $variant === null ? null : $products->get((string) $variant->product_id);

        return new CouponSubject(
            eventId: $product === null || $product->event_id === null ? null : (string) $product->event_id,
            registrationTypeId: null,
            productId: $product === null ? null : (string) $product->getKey(),
            variantId: $variant === null ? null : (string) $variant->getKey(),
        );
    }

    private function registrationSubject(CartLine $line): CouponSubject
    {
        $context = $line->binding_context ?? [];
        $eventId = $context['event_id'] ?? null;
        $typeIds = $context['registration_type_ids'] ?? [];
        $typeId = is_array($typeIds) ? ($typeIds[0] ?? null) : null;

        return new CouponSubject(
            eventId: is_string($eventId) ? $eventId : null,
            registrationTypeId: is_string($typeId) ? $typeId : null,
            productId: null,
            variantId: null,
        );
    }

    /**
     * @param  Collection<int, CartLine>  $cartLines
     * @return list<array{label: string, quantity: int, unit_amount_net: numeric-string, tax_class: string, discount_net: numeric-string}>
     */
    private function calculatorLines(Collection $cartLines, ?CouponPricing $pricing): array
    {
        return array_values($cartLines->map(static fn (CartLine $line): array => [
            'label' => $line->label,
            'quantity' => $line->quantity,
            'unit_amount_net' => (string) $line->unit_amount_net,
            'tax_class' => $line->tax_class->value,
            'discount_net' => $pricing?->discountNetFor((string) $line->getKey()) ?? '0.00',
        ])->all());
    }

    /**
     * @param  list<PricedLine>  $lines
     * @param  numeric-string  $subtotalGross
     * @return array{0: list<CouponCode>, 1: list<Coupon>, 2: list<array{code: string, refusal: CouponRefusal}>}
     */
    private function validCodes(Cart $cart, array $lines, string $subtotalGross): array
    {
        $rows = CartCouponCode::withoutBrandScope()
            ->where('cart_id', $cart->getKey())
            ->orderBy('position')
            ->with(['couponCode' => static fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->get();

        $codes = [];
        $coupons = [];
        $dropped = [];

        foreach ($rows as $row) {
            $check = $this->validator->check(
                (string) $cart->brand_id,
                $row->couponCode->code,
                (string) $cart->payer_user_id,
                $lines,
                $coupons,
                $subtotalGross,
            );

            if ($check->isValid()) {
                $codes[] = $check->code;
                $coupons[] = $check->coupon;

                continue;
            }

            $dropped[] = ['code' => $row->couponCode->code, 'refusal' => $check->refusal ?? CouponRefusal::Unknown];

            // The cart's own housekeeping, not the buyer's act: a code that
            // stopped applying leaves the cart the moment anybody prices it.
            $this->dispatcher
                ->as(Actor::system('commerce:coupons'))
                ->dispatch(RemoveCouponCode::class, $cart, (string) $row->coupon_code_id);
        }

        return [$codes, $coupons, $dropped];
    }
}

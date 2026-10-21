<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Exceptions\FulfillmentRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Observability\Metrics;

/**
 * The cart's fulfillment rule (F5b, D-COM-21, D-COM-25, ADR-0087 points 1–3),
 * asked where the buyer commits — `AddProductToCart` and `PlaceOrderFromCart`
 * — so the cart and the checkout can never disagree.
 *
 * **One target per cart.** Every live line names a `FulfillmentTarget`: a
 * registration line is `none`, a product line its product's type (and for
 * `pickup_at_event` its event). A product that would make a second target is
 * refused; the payer has one open cart (`carts_one_open_per_payer`), so the
 * way out is to complete or empty it first. The registration form places its
 * line without asking (Registration's submission cannot be refused from
 * here, ADR-0087), so the checkout asks again and refuses a mixed cart.
 *
 * **`pickup_at_event` is orderable** only while the product names an event,
 * the event has exactly one pickup point (`PickupPoints`) and the buyer holds
 * a valid ticket to it (`Platform\Audience\TicketHolding`, ADR-0085 —
 * resolved at call time, never in a constructor, and asked again at
 * checkout because a ticket may be revoked while the goods sit in the cart).
 * `shipping` is never orderable (D-COM-28).
 *
 * Every refusal is counted (`konventix_fulfillment_refusals_total`) before it
 * is thrown: a sale-day run of `no_pickup_point` is an organiser who has not
 * drawn, or has drawn two, pickup points.
 */
final class CartFulfillment
{
    public function __construct(private readonly PickupPoints $pickupPoints) {}

    /**
     * The variants behind a cart's product lines with their products, keyed
     * by variant id — read across the brand scope, filtered by the cart's
     * own brand, because a checkout may run where no brand resolves.
     *
     * @param  Collection<int, CartLine>  $lines
     * @return Collection<string, ProductVariant>
     */
    public function variantsFor(Cart $cart, Collection $lines): Collection
    {
        $ids = $lines->where('kind', CartLineKind::Product)->pluck('ref_id')->unique()->values()->all();

        if ($ids === []) {
            /** @var Collection<string, ProductVariant> $empty */
            $empty = new Collection;

            return $empty;
        }

        /** @var Collection<string, ProductVariant> $variants */
        $variants = ProductVariant::withoutBrandScope()
            ->where('brand_id', $cart->brand_id)
            ->whereKey($ids)
            ->with(['product' => static fn ($products) => $products->withoutGlobalScope(BrandScope::class)->with([
                'category' => static fn ($categories) => $categories->withoutGlobalScope(BrandScope::class),
            ])])
            ->get()
            ->keyBy('id');

        return $variants;
    }

    /**
     * The distinct targets of the given lines, in line order.
     *
     * @param  Collection<int, CartLine>  $lines
     * @param  SupportCollection<string, ProductVariant>  $variants  `variantsFor()`'s answer, or the caller's own with products loaded
     * @return list<FulfillmentTarget>
     */
    public function targetsOf(Collection $lines, SupportCollection $variants): array
    {
        $targets = [];

        foreach ($lines as $line) {
            $variant = $line->kind === CartLineKind::Product ? $variants->get($line->ref_id) : null;
            $target = $variant === null ? FulfillmentTarget::none() : FulfillmentTarget::ofProduct($variant->product);

            $targets[$target->key()] ??= $target;
        }

        return array_values($targets);
    }

    /**
     * Whether `$product` may join `$cart`, asked under the cart's row lock so
     * two concurrent adds of different types cannot both pass.
     *
     * @throws FulfillmentRefusedException
     */
    public function guardJoins(Cart $cart, Product $product): void
    {
        $lines = CartLine::withoutBrandScope()
            ->where('cart_id', $cart->getKey())
            ->whereNull('removed_at')
            ->orderBy('position')
            ->get();

        $joining = FulfillmentTarget::ofProduct($product);
        $current = null;

        // The first target the product does not share — in a cart the
        // registration form already mixed, that may not be the first line's.
        foreach ($this->targetsOf($lines, $this->variantsFor($cart, $lines)) as $target) {
            if (! $target->equals($joining)) {
                $current = $target;

                break;
            }
        }

        if ($current === null) {
            return;
        }

        throw $this->refused($cart->brand_id, $current->type === $joining->type
            ? FulfillmentRefusedException::otherEvent($product->name)
            : FulfillmentRefusedException::mixed($product->name, $joining->type, $current->type));
    }

    /**
     * Whether `$product` can be ordered at all by this payer: not a type that
     * is not sold yet, and for `pickup_at_event` an event, its one pickup
     * point and the payer's ticket. Returns the ticket and the pickup point a
     * checkout writes onto the order.
     *
     * @param  bool  $count  false for a page that only shows the answer (`problemWith()`)
     *
     * @throws FulfillmentRefusedException
     */
    public function guardOrderable(Product $product, string $payerUserId, bool $count = true): CheckedFulfillment
    {
        $type = $product->fulfillment_type;
        $brandId = (string) $product->brand_id;

        if (! $type->isSelectable()) {
            throw $this->refused($brandId, FulfillmentRefusedException::notAvailable($product->name, $type), $count);
        }

        if (! $type->needsEvent()) {
            return new CheckedFulfillment($type);
        }

        $eventId = $product->event_id;

        if ($eventId === null) {
            throw $this->refused($brandId, FulfillmentRefusedException::noEvent($product->name), $count);
        }

        $pickupPoint = $this->pickupPoints->forEvent($brandId, $eventId);

        if (! $pickupPoint->isResolved()) {
            throw $this->refused($brandId, FulfillmentRefusedException::noPickupPoint($product->name), $count);
        }

        // ADR-0085: resolved at call time, and not memoised — a revocation
        // in the same request must already be seen.
        $admissionId = app(TicketHolding::class)->admissionIdFor($payerUserId, $eventId);

        if ($admissionId === null) {
            // A buyer who paid for a ticket to this event and still meets this
            // has not assigned it to themselves: say so (asked here only).
            $boughtOne = app(BoughtTickets::class)->forEvent($brandId, $payerUserId, $eventId);

            throw $this->refused($brandId, FulfillmentRefusedException::noTicket($product->name, $boughtOne), $count);
        }

        return new CheckedFulfillment($type, $eventId, $admissionId, $pickupPoint->name());
    }

    /**
     * The checkout's question (ADR-0087 point 1): the cart's live lines name
     * one target, and the goods behind it are orderable by the payer now. All
     * products of one target share their type and event, so the first one
     * answers for every other.
     *
     * @param  Collection<int, CartLine>  $lines  the cart's live lines
     * @param  SupportCollection<string, ProductVariant>  $variants  `variantsFor()`'s answer
     *
     * @throws FulfillmentRefusedException
     */
    public function forCheckout(Cart $cart, Collection $lines, SupportCollection $variants, bool $count = true): CheckedFulfillment
    {
        $targets = $this->targetsOf($lines, $variants);

        if (count($targets) > 1) {
            $types = [];

            foreach ($targets as $target) {
                $types[$target->type->value] = $target->type;
            }

            throw $this->refused($cart->brand_id, count($types) > 1
                ? FulfillmentRefusedException::mixedCart(array_values($types))
                : FulfillmentRefusedException::otherEvent($this->firstProductOf($lines, $variants, $targets[1])->name ?? ''), $count);
        }

        $target = $targets[0] ?? FulfillmentTarget::none();
        $product = $this->firstProductOf($lines, $variants, $target);

        return $product === null
            ? new CheckedFulfillment(FulfillmentType::None)
            : $this->guardOrderable($product, $cart->payer_user_id, $count);
    }

    /**
     * What a cart page says before the buyer tries: null when the cart may be
     * checked out as far as fulfillment goes, else the message the checkout
     * would refuse with. Asks exactly what the checkout asks, without
     * counting a refusal nobody met yet.
     *
     * @param  Collection<int, CartLine>  $lines
     * @param  SupportCollection<string, ProductVariant>  $variants
     */
    public function problemWith(Cart $cart, Collection $lines, SupportCollection $variants): ?string
    {
        return $this->refusalFor($cart, $lines, $variants)?->getMessage();
    }

    /**
     * The same question as `problemWith()`, answered with the refusal itself:
     * the cart page also wants its way out (`ticketsUrl()`).
     *
     * @param  Collection<int, CartLine>  $lines
     * @param  SupportCollection<string, ProductVariant>  $variants
     */
    public function refusalFor(Cart $cart, Collection $lines, SupportCollection $variants): ?FulfillmentRefusedException
    {
        try {
            $this->forCheckout($cart, $lines, $variants, count: false);
        } catch (FulfillmentRefusedException $e) {
            return $e;
        }

        return null;
    }

    private function refused(string $brandId, FulfillmentRefusedException $refusal, bool $count = true): FulfillmentRefusedException
    {
        if ($count) {
            app(Metrics::class)->increment('fulfillment_refusals_total', [
                'brand' => BrandSlugs::of($brandId),
                'reason' => $refusal->reason->value,
            ]);
        }

        return $refusal;
    }

    /**
     * The product of the first line naming `$target`, null for none (a cart
     * of registrations only).
     *
     * @param  Collection<int, CartLine>  $lines
     * @param  SupportCollection<string, ProductVariant>  $variants
     */
    private function firstProductOf(Collection $lines, SupportCollection $variants, FulfillmentTarget $target): ?Product
    {
        foreach ($lines as $line) {
            $variant = $line->kind === CartLineKind::Product ? $variants->get($line->ref_id) : null;

            if ($variant !== null && FulfillmentTarget::ofProduct($variant->product)->equals($target)) {
                return $variant->product;
            }
        }

        return null;
    }
}

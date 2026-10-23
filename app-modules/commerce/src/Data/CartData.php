<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Coupons\PricedCart;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CouponCode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The cart page's whole shape (ADR-0047, Task 11): lines, a tax preview of
 * the totals checkout will recompute for real, and the offered settlement
 * accounts (ADR-0046) as one choice list with the default ticked
 * (ADR-0091) — the same `CheckoutAccountData` shape `pay/Show.vue` renders.
 * `expiresAt` is null when the payer has no open cart at all, which the page
 * reads as the empty state.
 *
 * ADR-0079: `subtotalGross` is the list-price total, `coupons` one row per
 * applied code (their `discountGross` add up to `subtotalGross − totalGross`),
 * `availableCoupons` the person's personal codes on offer, `droppedCoupons`
 * what this render took off and why, `acceptsCodes` whether the code field
 * shows (D-CPN-14), `zeroTotal` a cart a coupon made free (spec §8).
 */
#[TypeScript]
final class CartData extends Data
{
    /**
     * @param  list<CartLineData>  $lines
     * @param  list<RemovedCartLineData>  $removedLines
     * @param  list<CheckoutAccountData>  $accounts
     * @param  list<CartCouponData>  $coupons
     * @param  list<AvailableCouponData>  $availableCoupons
     * @param  list<DroppedCouponData>  $droppedCoupons
     */
    public function __construct(
        public readonly array $lines,
        /**
         * #219's undo window, as the page sees it: the lines the buyer has
         * removed and may still put back. Empty almost always — it is the
         * banner's own `v-if` — and never part of `lines` or the totals,
         * which is the whole point of the soft removal.
         */
        public readonly array $removedLines,
        public readonly string $totalNet,
        public readonly string $totalTax,
        public readonly string $totalGross,
        public readonly string $currency,
        public readonly ?string $expiresAt,
        public readonly array $accounts,
        /**
         * §33 UStDV vs §14 Abs. 4 UStG (#4,
         * `GermanVat::requiresBillingAddress()`): whether checkout will
         * refuse to complete without a billing address. The page reads
         * this to ask for the address up front rather than only after a
         * 422 — the authoritative check still lives server-side in
         * `PlaceOrderFromCart::guardBillingAddress()`, since the cart can
         * still change between this render and the submit.
         */
        public readonly bool $billingAddressRequired,
        /**
         * The operator's §19 UStG election as this preview's own
         * calculation resolved it (#244). The cart names no billing party
         * — `CartController` passes `billingVatId: null` — so the election
         * is the only thing that can move this total's VAT, and under it
         * "incl. VAT" beside the total claims a tax checkout will not
         * charge. The treatment, never `totalTax === '0.00'`: an empty
         * cart has no tax either and is no Kleinunternehmer.
         */
        public readonly bool $smallBusinessScheme,
        public readonly string $subtotalGross,
        public readonly array $coupons,
        public readonly array $availableCoupons,
        public readonly array $droppedCoupons,
        public readonly bool $acceptsCodes,
        public readonly bool $zeroTotal,
        /**
         * #182: the payer has no open cart but the sweep closed one within
         * `MyExpiredCartQuery::RECENT_HOURS`; the page explains the lapsed
         * reservation instead of a silently empty cart.
         */
        public readonly bool $expiredRecently = false,
        /**
         * F5b (ADR-0087): how this cart's goods would reach the buyer — null
         * for an empty cart and for one whose lines name more than one way.
         */
        public readonly ?FulfillmentData $fulfillment = null,
        /**
         * F5b: why the checkout would refuse this cart for a fulfillment
         * reason (mixed kinds, no ticket, no pickup point), in the buyer's
         * words; null when nothing stands in the way. The checkout asks
         * again (`PlaceOrderFromCart`), this is the page saying it first.
         */
        public readonly ?string $fulfillmentProblem = null,
        /**
         * F5c follow-up: where the buyer fixes `fulfillmentProblem` when it is
         * a missing ticket — "My tickets", to assign one to themselves; null
         * for every other reason.
         */
        public readonly ?string $fulfillmentProblemUrl = null,
        /**
         * D-COM-35 (#597): why the brand's bank transfer is missing from
         * `accounts` — the cart's goods are collected at an event too soon
         * for a transfer to be due by the day before it; null otherwise.
         */
        public readonly ?string $transferNotice = null,
        /**
         * D-COM-38 (#618): why no payment method is offered although the
         * brand has accounts — the lines' ticket types share none — naming
         * the items and what each allows, and asking for separate checkouts;
         * null when something is offered, when nothing is owed, and when the
         * brand has no account to offer (the page's own sentence then). The
         * checkout refuses with the same words (`PlaceOrderFromCart`).
         */
        public readonly ?string $paymentMethodsProblem = null,
        /**
         * ADR-0091 point 3, D-COM-37: the id of the account whose radio is
         * ticked in advance on step one — the lines' shared type default,
         * else the brand's default, else the first offered
         * (`Settlement\DefaultPaymentMethod`). Null while nothing is
         * offered.
         */
        public readonly ?string $defaultChoice = null,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md). `$priced` is null for a
     * payer without lines: no subtotal, no codes.
     *
     * @param  list<CartLineData>  $lines
     * @param  list<RemovedCartLineData>  $removedLines
     * @param  list<CheckoutAccountData>  $accounts
     * @param  list<AvailableCouponData>  $availableCoupons
     * @param  list<array{code: string, refusal: CouponRefusal}>|null  $dropped  what the buyer still has to be told; null reads it off `$priced`
     */
    public static function ofCart(
        ?Cart $cart,
        array $lines,
        array $removedLines,
        string $totalNet,
        string $totalTax,
        string $totalGross,
        string $currency,
        array $accounts,
        bool $billingAddressRequired,
        bool $smallBusinessScheme,
        ?PricedCart $priced = null,
        array $availableCoupons = [],
        bool $acceptsCodes = false,
        ?array $dropped = null,
        bool $expiredRecently = false,
        ?FulfillmentData $fulfillment = null,
        ?string $fulfillmentProblem = null,
        ?string $fulfillmentProblemUrl = null,
        ?string $transferNotice = null,
        ?string $paymentMethodsProblem = null,
        ?string $defaultChoice = null,
    ): self {
        return new self(
            lines: $lines,
            removedLines: $removedLines,
            totalNet: $totalNet,
            totalTax: $totalTax,
            totalGross: $totalGross,
            currency: $currency,
            expiresAt: $cart?->expires_at->toIso8601String(),
            accounts: $accounts,
            billingAddressRequired: $billingAddressRequired,
            smallBusinessScheme: $smallBusinessScheme,
            subtotalGross: $priced === null ? '0.00' : $priced->subtotalGross,
            coupons: $priced === null ? [] : array_map(
                static fn (CouponCode $code): CartCouponData => CartCouponData::ofCode($code, $priced->discountGrossForCoupon((string) $code->coupon_id)),
                $priced->appliedCodes,
            ),
            availableCoupons: $availableCoupons,
            droppedCoupons: array_map(
                static fn (array $row): DroppedCouponData => DroppedCouponData::ofDropped($row['code'], $row['refusal']),
                $dropped ?? ($priced === null ? [] : $priced->dropped),
            ),
            acceptsCodes: $acceptsCodes,
            zeroTotal: $priced !== null && $priced->isZeroTotal(),
            expiredRecently: $expiredRecently,
            fulfillment: $fulfillment,
            fulfillmentProblem: $fulfillmentProblem,
            fulfillmentProblemUrl: $fulfillmentProblemUrl,
            transferNotice: $transferNotice,
            paymentMethodsProblem: $paymentMethodsProblem,
            defaultChoice: $defaultChoice,
        );
    }
}

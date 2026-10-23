<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ApplyCouponCode;
use Konventix\Commerce\Actions\ChangeCartLineQuantity;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\RemoveCartLine;
use Konventix\Commerce\Actions\RemoveCouponCode;
use Konventix\Commerce\Actions\RestoreCartLine;
use Konventix\Commerce\Cart\ProductPageUrls;
use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Coupons\CouponCheck;
use Konventix\Commerce\Coupons\PricedCart;
use Konventix\Commerce\Coupons\ValidateCouponCode;
use Konventix\Commerce\Data\AddToCartData;
use Konventix\Commerce\Data\AvailableCouponData;
use Konventix\Commerce\Data\CartCouponData;
use Konventix\Commerce\Data\CartData;
use Konventix\Commerce\Data\CartLineData;
use Konventix\Commerce\Data\CartLineQuantityData;
use Konventix\Commerce\Data\CheckoutAccountData;
use Konventix\Commerce\Data\DroppedCouponData;
use Konventix\Commerce\Data\FulfillmentData;
use Konventix\Commerce\Data\RemovedCartLineData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Events\CheckoutConsentGiven;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Exceptions\CouponRefusedException;
use Konventix\Commerce\Exceptions\FulfillmentRefusedException;
use Konventix\Commerce\Exceptions\PreOrderClosedException;
use Konventix\Commerce\Exceptions\StockExhaustedException;
use Konventix\Commerce\Fulfillment\CartFulfillment;
use Konventix\Commerce\Fulfillment\DescribeFulfillment;
use Konventix\Commerce\Http\Controllers\Concerns\ChoosesSettlementAccount;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Queries\CartVariantsQuery;
use Konventix\Commerce\Queries\MyCartQuery;
use Konventix\Commerce\Queries\MyExpiredCartQuery;
use Konventix\Commerce\Settlement\CheckoutConsentSlots;
use Konventix\Commerce\Settlement\DefaultPaymentMethod;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\NoPaymentSettlementAdapter;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Tax\GermanVat;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Operators\OperatorSettings;
use LogicException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The person-owned cart page and its lines (ADR-0047, Task 11), on the
 * brand's own domain behind `ensure-brand` + `auth`
 * (`routes/web/commerce.php`) — a guest never reaches any of this, and the
 * cart is on for every brand (ADR-0080).
 *
 * Brand scoping is `BelongsToBrand`'s global scope throughout: this
 * controller only ever runs on a brand host, unlike the operator console.
 */
final class CartController
{
    use ChoosesSettlementAccount;

    /** The session scope this path records its choice under. */
    private const string CHOICE_SCOPE = 'cart';

    /** The choice a €0 cart makes instead of an account (spec §8). */
    private const string NO_PAYMENT = NoPaymentSettlementAdapter::PROVIDER;

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly OperatorSettings $operatorSettings,
        private readonly SettlementAdapterRegistry $registry,
        private readonly CheckoutConsentSlots $consentSlots,
        private readonly OfferedSettlementAccounts $offered,
        private readonly CartPricing $cartPricing,
        private readonly ValidateCouponCode $coupons,
        private readonly CartFulfillment $fulfillment,
        private readonly DescribeFulfillment $describeFulfillment,
        private readonly DefaultPaymentMethod $defaults,
    ) {}

    public function show(Request $request, BrandContext $brandContext): Response|RedirectResponse
    {
        $brand = $brandContext->current();
        abort_if($brand === null, 404);

        // GitLab #205, review 6 finding 5: a republished contract text is
        // settled before the form is shown, not after the payer has picked
        // an account and ticked the box. Loop-free — `policies.required`
        // carries no gate of its own — and the intent it remembers brings
        // them straight back here.
        $redirect = $this->outstandingConsentRedirect($request, route('commerce.cart.show', absolute: false));

        if ($redirect !== null) {
            return $redirect;
        }

        $cart = $this->openCartFor();
        $lines = $cart?->lines()->get() ?? new Collection;

        // Step one is also where the choice is un-made (ADR-0066 D-CPL-07):
        // coming back to the cart clears the provider and the billing
        // fields, and with them any acceptance the confirmation step had
        // collected against that provider.
        //
        // Unlike the pay page, this step is never skipped for a brand with a
        // single account: step one here *is* the cart, which the payer has to
        // see whatever the provider situation is. The choice is then a single
        // "continue" button, which is the same thing D-CPL-07 asks for.
        if ($cart !== null) {
            $this->forgetCheckoutState($request, $cart);
        }

        // ADR-0079: the one pricing the confirm step and checkout also run —
        // the live lines, the codes still valid (one that went invalid is
        // dropped here, with its reason), the discounts, the tax.
        $variantsById = $this->dispatcher
            ->query(CartVariantsQuery::class, $lines->where('kind', CartLineKind::Product)->pluck('ref_id')->all())
            ->with('product.category')
            ->get()
            ->keyBy('id');

        $priced = $cart === null || $lines->isEmpty() ? null : $this->cartPricing->price($cart, liveLines: $lines, variants: $variantsById);
        $calculation = $priced?->calculation;
        $totalNet = $calculation === null ? '0.00' : $calculation->totalNet;
        $totalTax = $calculation === null ? '0.00' : $calculation->totalTax;
        $totalGross = $calculation === null ? '0.00' : $calculation->totalGross;
        $currency = $this->operatorSettings->currencyForBrand($brand->id);

        $productUrls = app(ProductPageUrls::class)->forVariantIds($variantsById->keys());

        // The goods lines in cart order, each followed by its deposit row
        // when it carries one (D-COM-26): `flatMap` keeps the Pfand beside
        // the goods it belongs to.
        $lineData = array_values($lines->values()->flatMap(function (CartLine $line) use ($priced, $variantsById, $productUrls): array {
            $variant = $line->kind === CartLineKind::Product ? $variantsById->get($line->ref_id) : null;

            $rows = [CartLineData::ofLine(
                $line,
                // The list price (spec §11): the subtotal adds these up and
                // each code's row takes its share off.
                $priced?->listLineGross[(string) $line->getKey()] ?? $line->unit_amount_net,
                $variant === null ? null : $variant->remaining() + $line->quantity,
                url: match ($line->kind) {
                    CartLineKind::Product => $productUrls[$line->ref_id] ?? null,
                    CartLineKind::Registration => route('registration.mine.show', ['registration' => $line->ref_id], absolute: false),
                },
                ageRestriction: $variant?->product->age_restriction,
                preOrderClosed: $variant !== null && $variant->product->preOrderClosed(),
            )];

            $deposit = $priced?->depositLineFor((string) $line->getKey());

            if ($deposit !== null) {
                $rows[] = CartLineData::ofDeposit($line, $deposit);
            }

            return $rows;
        })->all());

        // #219: the lines inside their undo window, alongside the ones
        // still in the cart. They are read off `Cart::removedLines()`, the
        // one relation that sees past the `removed_at` filter, and they are
        // deliberately not in the tax calculation above — a removed line is
        // not part of what the buyer is about to pay.
        $removedLineData = $cart === null ? [] : array_values($cart->removedLines()->get()->map(
            fn (CartLine $line): RemovedCartLineData => RemovedCartLineData::ofLine(
                $line,
                url: $line->kind === CartLineKind::Registration
                    ? route('registration.mine.show', ['registration' => $line->ref_id], absolute: false)
                    : null,
            ),
        )->all());

        // D-CPN-08 / D-CPN-14: personal codes are offered, not applied; the
        // field itself shows only where typing a code could help.
        $appliedIds = $priced === null ? [] : array_map(static fn (CouponCode $code): string => (string) $code->getKey(), $priced->appliedCodes);
        $available = $priced === null ? [] : array_values($this->coupons
            ->availablePersonalCodes($brand->id, (string) $request->user()->getAuthIdentifier())
            ->reject(static fn (CouponCode $code): bool => in_array((string) $code->getKey(), $appliedIds, true))
            ->map(static fn (CouponCode $code): AvailableCouponData => AvailableCouponData::ofCode($code, $currency))
            ->all());
        $acceptsCodes = $priced !== null && ($available !== [] || $this->coupons->acceptsSharedCodes($brand->id));

        $accounts = $this->offeredAccounts($brand->id, $cart, $lines, $variantsById);
        // #619: invoice beside the accounts, where every line lists it.
        $invoiceOffered = $cart !== null && $this->offered->offersInvoiceForCart($cart, $lines);
        $defaultChoice = $this->defaults->choiceFor($brand->id, $lines, $accounts, $invoiceOffered);

        // No legal text on this page since ADR-0066: the list depends on the
        // provider, and the provider is chosen here (spec §6.3). What the
        // payer is agreeing to is named on `cart/Confirm`, together with the
        // one accept control.
        return Inertia::render('cart/Show', [
            'cart' => CartData::ofCart(
                $cart,
                $lineData,
                $removedLineData,
                $totalNet,
                $totalTax,
                $totalGross,
                $currency,
                // ADR-0091 point 3: one choice list, in the order it is read
                // in — the accounts, then invoice (#619).
                [
                    ...array_values($this->defaults->orderedAccounts($accounts)->map(fn (SettlementAccount $account): CheckoutAccountData => CheckoutAccountData::ofAccount(
                        $account,
                        $this->registry->forProvider($account->provider),
                    ))->all()),
                    ...($invoiceOffered ? [CheckoutAccountData::ofInvoice(InvoiceRoute::termsDaysOf($lines))] : []),
                ],
                // §33 UStDV vs §14 Abs. 4 UStG (#4): the same figure
                // `PlaceOrderFromCart::guardBillingAddress()` checks at
                // submit time, shown here so the page can ask for the
                // address up front rather than only after a 422 — after
                // coupons, since that is what is paid.
                GermanVat::requiresBillingAddress($totalGross),
                // What the price label may claim (#244): the treatment this
                // very preview resolved, not a zero total. `billingVatId`
                // is null above, so §19 is the only thing that can move it
                // here — and an empty cart is no Kleinunternehmer.
                $calculation !== null && $calculation->treatment === TaxTreatment::SmallBusiness,
                $priced,
                $available,
                $acceptsCodes,
                $cart === null || $priced === null ? [] : $this->droppedNotice($request, $cart, $priced),
                // #182: a buyer back after the sweep sees why, not an empty cart.
                $cart === null && $this->dispatcher->query(MyExpiredCartQuery::class)->exists(),
                ...[
                    ...$this->fulfillmentOf($cart, $lines, $variantsById),
                    'transferNotice' => $this->transferNotice($brand->id, $cart, $accounts, $lines),
                    // Nothing is owed on a €0 cart (spec §8): no method is chosen.
                    'paymentMethodsProblem' => $cart === null || $priced === null || $priced->isZeroTotal()
                        ? null
                        : $this->offered->conflictForCart($cart, $lines, $variantsById, $accounts),
                    // The radio ticked in advance: the lines' shared type
                    // default, else the brand's, else the first offered.
                    'defaultChoice' => $defaultChoice,
                ],
            )->toArray(),
        ]);
    }

    /**
     * D-COM-35 (#597): a bank transfer the brand offers but this cart may not
     * use — its goods are collected at an event too soon for one — is
     * explained rather than silently missing from the buttons.
     *
     * Said only where the rule is what keeps the transfer out: a line whose
     * ticket type does not list it (ADR-0091) would keep it out anyway.
     *
     * @param  SupportCollection<int, SettlementAccount>  $accounts  the cart's offer
     * @param  Collection<int, CartLine>  $lines
     */
    private function transferNotice(string $brandId, ?Cart $cart, SupportCollection $accounts, Collection $lines): ?string
    {
        if ($cart === null || ! $this->offered->withholdsTransfer($this->offered->displayForBrand($brandId), $accounts, $lines)) {
            return null;
        }

        return __('Bank transfer is not offered for this order: its goods are collected at the event, and a transfer could no longer be due by the day before it.');
    }

    /**
     * F5b (ADR-0087): how the cart's goods would reach the buyer, and what
     * would stop the checkout — the same `CartFulfillment` question the
     * checkout asks, without counting a refusal nobody met yet.
     *
     * @param  Collection<int, CartLine>  $lines
     * @param  SupportCollection<string, ProductVariant>  $variants
     * @return array{fulfillment: ?FulfillmentData, fulfillmentProblem: ?string, fulfillmentProblemUrl: ?string}
     */
    private function fulfillmentOf(?Cart $cart, Collection $lines, SupportCollection $variants): array
    {
        if ($cart === null || $lines->isEmpty()) {
            return ['fulfillment' => null, 'fulfillmentProblem' => null, 'fulfillmentProblemUrl' => null];
        }

        $refusal = $this->fulfillment->refusalFor($cart, $lines, $variants);

        return [
            'fulfillment' => $this->describedFulfillment($cart, $lines, $variants),
            'fulfillmentProblem' => $refusal?->getMessage(),
            // The way out of a missing ticket: assign it to yourself.
            'fulfillmentProblemUrl' => $refusal?->ticketsUrl(),
        ];
    }

    /**
     * The cart's one way of handing over, described; null for a cart whose
     * lines name more than one.
     *
     * @param  Collection<int, CartLine>  $lines
     * @param  SupportCollection<string, ProductVariant>  $variants
     */
    private function describedFulfillment(Cart $cart, Collection $lines, SupportCollection $variants): ?FulfillmentData
    {
        $targets = $this->fulfillment->targetsOf($lines, $variants);

        return count($targets) === 1 ? $this->describeFulfillment->forTarget($cart->brand_id, $targets[0]) : null;
    }

    public function storeLine(AddToCartData $data, Request $request, BrandContext $brandContext): RedirectResponse
    {
        $brand = $brandContext->current();
        abort_if($brand === null, 404);

        // Published only — an operator's draft product must not be
        // addable to a cart just because its variant id leaked somehow;
        // the shop itself never links to one.
        $variant = $this->dispatcher
            ->query(CartVariantsQuery::class, [$data->variantId], true)
            ->firstOrFail();
        $cart = $this->dispatcher->dispatch(OpenCart::class, $brand->id, (string) $request->user()->getAuthIdentifier());

        try {
            $this->dispatcher->dispatch(AddProductToCart::class, $cart, $variant, $data->quantity);
        } catch (StockExhaustedException) {
            throw ValidationException::withMessages([
                'quantity' => __('Not enough stock remains.'),
            ]);
        } catch (PreOrderClosedException $e) {
            // D-COM-33: the message names the product and the moment.
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        } catch (FulfillmentRefusedException $e) {
            // ADR-0087: another way of handing over than the cart's, no
            // ticket to the event, no pickup point — said as it stands. A
            // missing ticket also names its way out (`ticketsUrl`, "My
            // tickets"), which the product page shows as a link.
            throw ValidationException::withMessages(array_filter([
                'quantity' => $e->getMessage(),
                'ticketsUrl' => $e->ticketsUrl(),
            ]));
        }

        return back();
    }

    public function updateLine(CartLineQuantityData $data, string $line): RedirectResponse
    {
        $cartLine = $this->cartLineFor($line);

        try {
            $this->dispatcher->dispatch(ChangeCartLineQuantity::class, $cartLine, $data->quantity);
        } catch (StockExhaustedException) {
            throw ValidationException::withMessages([
                'quantity' => __('Not enough stock remains.'),
            ]);
        } catch (PreOrderClosedException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        } catch (LogicException) {
            throw ValidationException::withMessages([
                'quantity' => __("This line's quantity is fixed."),
            ]);
        }

        return back();
    }

    /**
     * Removal stays one click (#219, operator decision 2026-09-22 — an undo
     * window, explicitly *not* a confirmation dialog). What changed is
     * behind it: a registration line is soft-removed and keeps holding
     * everything it held until the window closes, so this request no longer
     * cancels anything. `RemoveCartLine`'s docblock has the whole shape.
     */
    public function destroyLine(string $line): RedirectResponse
    {
        $this->dispatcher->dispatch(RemoveCartLine::class, $this->cartLineFor($line));

        return back();
    }

    /**
     * The undo (#219). A POST rather than a DELETE-undoing-DELETE: it
     * restores a row, and `back()` re-renders the cart with the line in its
     * place and the banner gone.
     *
     * `removedCartLineFor()` resolves the id through the payer's own open
     * cart's *removed* lines, so a line that is in the cart, that belongs
     * to somebody else, or whose window has already closed simply 404s —
     * which is also what makes a double-tapped undo harmless.
     */
    public function restoreLine(string $line): RedirectResponse
    {
        $this->dispatcher->dispatch(RestoreCartLine::class, $this->removedCartLineFor($line));

        return back();
    }

    /**
     * Applies a typed or offered code to the payer's open cart (spec §6).
     * A refusal is an error on `code`, worded by `CouponRefusal::message()`
     * — never naming the coupon a code would have reached. Throttled by
     * `coupon-apply` (route file).
     */
    public function storeCoupon(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
        ]);

        $cart = $this->dispatcher->query(MyCartQuery::class)->firstOrFail();

        /** @var CouponCheck $check */
        $check = $this->dispatcher->dispatch(ApplyCouponCode::class, $cart, (string) $validated['code']);

        if (! $check->isValid()) {
            throw ValidationException::withMessages([
                'code' => ($check->refusal ?? CouponRefusal::Unknown)->message(),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Code applied.')]);

        return back();
    }

    /**
     * The ✕ beside an applied code. Resolved through the payer's own open
     * cart, so a code id from somebody else's cart removes nothing.
     */
    public function destroyCoupon(string $couponCode): RedirectResponse
    {
        $cart = $this->dispatcher->query(MyCartQuery::class)->firstOrFail();

        $this->dispatcher->dispatch(RemoveCouponCode::class, $cart, $couponCode);

        return back();
    }

    /**
     * Step one's submit (ADR-0066 §6.3, D-CPL-07): the payer picked a
     * provider and, where the total needs one, filled in a billing address.
     *
     * Neither is a declaration of anything — no text has been shown yet — so
     * nothing is recorded and nothing is emitted. Both wait in the session
     * for the confirmation step, which is where the texts that depend on the
     * provider are resolved and where the single accept control lives.
     *
     * #619: invoice is chosen like an account, offered only where every line
     * lists it, and asks for the full billing address here, whatever the
     * total (`InvoiceRoute::guardBillingParty()`) — the field errors land on
     * the fields of this page. `PlaceOrderFromCart` asks again.
     */
    public function choose(Request $request): SymfonyResponse
    {
        $validated = $request->validate([
            'account' => ['required', 'string', 'max:32'],
            ...self::billingFieldRules(),
        ]);

        $cart = $this->cartForCheckout();

        // Spec §8: a cart a coupon took to €0 picks "no payment needed"
        // instead of an account — and only such a cart may.
        if ($validated['account'] === self::NO_PAYMENT) {
            if (! $this->cartIsFree($cart)) {
                throw ValidationException::withMessages([
                    'account' => __('Choose one of the offered payment options.'),
                ]);
            }

            $accountId = self::NO_PAYMENT;
        } elseif ($this->isInvoiceChoice($validated['account'])) {
            if (! $this->offered->offersInvoiceForCart($cart)) {
                throw ValidationException::withMessages([
                    'account' => $this->offered->conflictForCart($cart) ?? __('Choose one of the offered payment options.'),
                ]);
            }

            InvoiceRoute::guardBillingParty(self::billingPartyOf(
                (string) $request->user()->name,
                (string) $request->user()->email,
                self::billingValues($validated),
                invoice: true,
            ));

            $accountId = InvoiceRoute::KEY;
        } else {
            $account = $this->offeredAccountFor($validated['account'], $this->offeredAccounts($cart->brand_id, $cart));

            if ($account === null) {
                throw ValidationException::withMessages([
                    // D-COM-38: lines that share no method are told apart from
                    // a stale choice — the page behind this redirect shows the
                    // same sentence.
                    'account' => $this->offered->conflictForCart($cart) ?? __('Choose one of the offered payment options.'),
                ]);
            }

            $accountId = (string) $account->getKey();
        }

        $this->rememberAccountId($request, self::CHOICE_SCOPE, (string) $cart->getKey(), $accountId);
        $this->rememberBilling($request, self::CHOICE_SCOPE, (string) $cart->getKey(), $validated);

        return redirect()->route('commerce.cart.confirm');
    }

    /**
     * Step two: what is being bought, how it will be paid, the texts that
     * apply to *this* purchase through *that* provider, and the one control
     * that accepts them (ADR-0066 §6.3).
     */
    public function confirm(Request $request, BrandContext $brandContext): Response|RedirectResponse
    {
        $brand = $brandContext->current();
        abort_if($brand === null, 404);

        $redirect = $this->outstandingConsentRedirect($request, route('commerce.cart.confirm', absolute: false));

        if ($redirect !== null) {
            return $redirect;
        }

        $cart = $this->openCartFor();

        if ($cart === null) {
            return redirect()->route('commerce.cart.show');
        }

        $lines = $cart->lines()->get();
        $noPayment = $this->choseNoPayment($request, $cart);
        $invoice = ! $noPayment && $this->choseInvoice($request, $cart, $lines);
        $account = $noPayment || $invoice ? null : $this->confirmedAccountFor($request, $cart, $lines);

        // No provider on record (a direct link, a cleared session) or an
        // empty cart: back to step one, which fixes both. So is an invoice
        // the lines no longer allow (one was added since).
        if (($account === null && ! $noPayment && ! $invoice) || $lines->isEmpty()) {
            return redirect()->route('commerce.cart.show');
        }

        // Priced once, for the page and for the "is it really free" check.
        $priced = $this->cartPricing->price($cart, liveLines: $lines);
        $calculation = $priced->calculation;

        // F5b (ADR-0087): the pickup point or address the order will name.
        $fulfillment = $this->describedFulfillment($cart, $lines, $this->fulfillment->variantsFor($cart, $lines));

        // "No payment needed" for a cart that costs money again (a code
        // dropped since step one): back to step one.
        if ($noPayment && bccomp($calculation->totalGross, '0', 2) > 0) {
            return redirect()->route('commerce.cart.show');
        }

        return Inertia::render('cart/Confirm', [
            'summary' => [
                'currency' => $this->operatorSettings->currencyForBrand($brand->id),
                // #244, as on step one: the resolved treatment decides
                // whether the total may be labelled "incl. VAT" at all —
                // and this is the page carrying the §312j (3) BGB button.
                'smallBusinessScheme' => $calculation->treatment === TaxTreatment::SmallBusiness,
                'totalNet' => $calculation->totalNet,
                'totalTax' => $calculation->totalTax,
                'totalGross' => $calculation->totalGross,
                // ADR-0079 / spec §11: list prices, then one row per code.
                'subtotalGross' => $priced->subtotalGross,
                'coupons' => array_map(
                    static fn (CouponCode $code): array => CartCouponData::ofCode($code, $priced->discountGrossForCoupon((string) $code->coupon_id))->toArray(),
                    $priced->appliedCodes,
                ),
                'droppedCoupons' => array_map(
                    static fn (array $dropped): array => DroppedCouponData::ofDropped($dropped['code'], $dropped['refusal'])->toArray(),
                    $this->droppedNotice($request, $cart, $priced),
                ),
                // Each goods line, followed by its deposit line (D-COM-26).
                'lines' => array_values($lines->values()->flatMap(function (CartLine $line) use ($priced): array {
                    $rows = [[
                        'label' => $line->label,
                        'quantity' => $line->quantity,
                        'lineGross' => $priced->listLineGross[(string) $line->getKey()] ?? $line->unit_amount_net,
                    ]];

                    $depositGross = $priced->depositGross[(string) $line->getKey()] ?? null;

                    if ($depositGross !== null) {
                        $rows[] = [
                            'label' => $line->depositLabel(),
                            'quantity' => $line->quantity,
                            'lineGross' => $depositGross,
                        ];
                    }

                    return $rows;
                })->all()),
                'fulfillment' => $fulfillment !== null && $fulfillment->type->needsHandover() ? $fulfillment->toArray() : null,
            ],
            'account' => match (true) {
                $invoice => CheckoutAccountData::ofInvoice(InvoiceRoute::termsDaysOf($lines))->toArray(),
                $account === null => null,
                default => CheckoutAccountData::ofAccount(
                    $account,
                    $this->registry->forProvider($account->provider),
                )->toArray(),
            },
            // Spec §8: "Nothing to pay" and "Complete order" instead of the
            // provider line and the §312j button text.
            'zeroTotal' => $noPayment,
            // #619: the texts bound to `settlement_provider = invoice` apply.
            'consentSlots' => $this->consentSlots->contributions(
                $this->bindingContextForCart($cart, $lines, $invoice ? InvoiceRoute::KEY : ($account->provider ?? self::NO_PAYMENT)),
            ),
            'startUrl' => route('commerce.cart.checkout', absolute: false),
            'backUrl' => route('commerce.cart.show', absolute: false),
        ]);
    }

    public function checkout(Request $request): SymfonyResponse
    {
        // GitLab #205: the page gate is the one a payer normally meets; this
        // is the one that holds when the version was published between the
        // render and the submit. Checked before validation so the payer is
        // not first told to tick a box on a page they are about to be sent
        // away from. The intent is the confirmation page, deliberately, not
        // this POST: agreeing has to land them back where they were, and a
        // consent screen may not replay a purchase.
        $redirect = $this->outstandingConsentRedirect($request, route('commerce.cart.confirm', absolute: false));

        if ($redirect !== null) {
            return $redirect;
        }

        $cart = $this->cartForCheckout();

        // The provider the confirmation step actually rendered its list
        // against (ADR-0066 §6.3 point 3). Without one there is nothing this
        // POST could be a declaration about, and the payer goes back to the
        // cart to choose.
        $lines = $cart->lines()->get();
        $noPayment = $this->choseNoPayment($request, $cart);
        $invoice = ! $noPayment && $this->choseInvoice($request, $cart, $lines);
        $account = $noPayment || $invoice ? null : $this->confirmedAccountFor($request, $cart, $lines);
        $provider = match (true) {
            $invoice => InvoiceRoute::KEY,
            $account === null => self::NO_PAYMENT,
            default => $account->provider,
        };

        // Nothing usable on record: refused the way any other rejected form
        // field is, with an error on `account` on the page that can fix it.
        if ($account === null && ! $noPayment && ! $invoice) {
            throw ValidationException::withMessages([
                'account' => __('Choose one of the offered payment options.'),
            ]);
        }

        $context = $this->bindingContextForCart($cart, $lines, $provider);
        $consentSlots = $this->consentSlots->contributions($context);

        // "Zahlungspflichtig bestellen" concludes the contract, so the
        // declaration is a field of this request, not a courtesy on the page
        // (GitLab #2). `accepted` is what puts the error on `accept_terms`
        // for the control that raised it (ADR-0055). Demanded only where
        // there is something to declare: an instance where nothing applies
        // renders no control, and a checkout that insisted on one anyway
        // could never be completed.
        //
        // Deliberately not a Data object for this form (unlike
        // `storeLine()`/`AddToCartData`): injecting one validates before the
        // method body runs, the same as a `FormRequest`, which would run it
        // *before* the outstanding-consent gate above — exactly the ordering
        // GitLab #205 fixed.
        $validated = $request->validate($this->consentSlots->declarationRequired($consentSlots)
            ? ['account' => ['required', 'string', 'max:32'], 'accept_terms' => ['accepted']]
            : ['account' => ['required', 'string', 'max:32']]);

        // The posted account has to be the remembered one: a POST naming
        // another provider is a declaration about a list this payer was
        // never shown (D-CPL-07).
        $expectedAccount = match (true) {
            $invoice => InvoiceRoute::KEY,
            $account === null => self::NO_PAYMENT,
            default => (string) $account->getKey(),
        };

        if ($validated['account'] !== $expectedAccount) {
            throw ValidationException::withMessages([
                'account' => __('The payment option changed. Please confirm the documents for the option you picked.'),
            ]);
        }

        // ADR-0048: a cart order needs a billing party to invoice against
        // once it is paid. Name and email always come from the account; the
        // address fields come from step one, where they were collected —
        // required or not is `PlaceOrderFromCart`'s own call, once it knows
        // the cart's actual computed total (#4, `BillingPartyData::ofAccount`'s
        // own docblock). They ride the session rather than this POST because
        // the confirmation page is about the documents and the money, not
        // about re-typing an address (ADR-0066 §6.3).
        $billingParty = self::billingPartyOf(
            (string) $request->user()->name,
            (string) $request->user()->email,
            $this->rememberedBilling($request, self::CHOICE_SCOPE, (string) $cart->getKey()),
            invoice: $invoice,
        );

        // Recorded as soon as the order it authorises exists, and before
        // the provider is called (#192): the declaration names the order, so
        // it cannot go out earlier, and an adapter failure a moment later
        // must not lose the record that it was made. `PlaceOrderFromCart`
        // runs the closure once it has placed or reused the order; a
        // checkout refused before that (a missing billing address, a closed
        // cart) authorised nothing and records nothing. Dated at this POST,
        // which is when the payer declared. Compliance decides which
        // documents and which version — Commerce never writes a consent row
        // (ADR-0004) — and it resolves the very context this page rendered,
        // which travels on the event (D-CPL-07 point 4).
        $declare = null;

        if ($this->consentSlots->declarationRequired($consentSlots)) {
            $bag = $context['bindingContext'];
            $bag['settlement_provider'] = $provider;
            $acceptedAt = now()->toIso8601String();

            $declare = function (Order $order) use ($request, $cart, $bag, $acceptedAt): void {
                $bag['order_id'] = (string) $order->getKey();

                event(new CheckoutConsentGiven(
                    brandId: $cart->brand_id,
                    subjectId: (string) $request->user()->getAuthIdentifier(),
                    captureContext: 'checkout',
                    acceptedAt: $acceptedAt,
                    bindingContext: $bag,
                    orderId: (string) $order->getKey(),
                ));
            };
        }

        // Only the Action's own guards (cart state, account offered) are
        // caught here — a real adapter failure past that point must reach
        // the payer the way `CheckoutController::start()` lets it, not
        // disguised as a 409 domain refusal.
        //
        // The provider sends the payer back to the order's own page
        // (`commerce.mine.show`, Task 3 of the 2026-09-21 bugfix round),
        // never to this cart: it is `checked_out` by then and the page
        // greeted a payer who had just paid with "Your cart is empty". A
        // closure, because the order does not exist yet — the Action
        // resolves it once it has placed or reused one. Absolute on
        // purpose: the URL leaves this host for the provider's session.
        try {
            $redirect = $this->dispatcher->dispatch(
                PlaceOrderFromCart::class,
                $cart,
                $invoice ? new InvoiceRoute : $account,
                fn (Order $order): string => route('commerce.mine.show', ['order' => $order->getKey()]),
                $billingParty,
                $declare,
            );
        } catch (CartCheckoutRefusedException $e) {
            abort(409, $e->getMessage());
        } catch (PreOrderClosedException|FulfillmentRefusedException $e) {
            // D-COM-33: a product in the cart is past its pre-order deadline.
            // ADR-0087: the cart mixes ways of handing over, or the ticket or
            // the pickup point a pickup at the event needs is gone. The buyer
            // goes back to the cart with the reason, where the line is marked
            // (or the cart says what is wrong) and can be removed; the choice
            // goes too, since the total is about to change.
            $this->forgetCheckoutState($request, $cart);

            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return redirect()->route('commerce.cart.show');
        } catch (CouponRefusedException $e) {
            // Spec §6: a code that can no longer be used sends the buyer back
            // to the cart, which re-prices without it — never a higher charge
            // than the confirm page showed. The choice goes too: the new total
            // may need a different one (a €0 cart that costs money again).
            $this->forgetCheckoutState($request, $cart);

            Inertia::flash('toast', ['type' => 'warning', 'message' => __('The code :code can no longer be used: :reason', [
                'code' => $e->couponCode,
                'reason' => $e->refusal->message(),
            ])]);

            return redirect()->route('commerce.cart.show');
        }

        // The choice and the address have done their work. A payer who
        // comes back chooses again and is shown the list again — which is
        // the whole point of clearing it (D-CPL-07).
        $this->forgetCheckoutState($request, $cart);

        // A hard redirect out of the SPA to the provider's hosted page.
        return Inertia::location($redirect->url);
    }

    /**
     * The consent screen when this payer owes agreement to a contract text,
     * null when they do not (GitLab #205).
     *
     * `$intended` is a page, never a POST: agreeing has to land them back
     * where they were, and a consent screen may not replay a purchase.
     */
    private function outstandingConsentRedirect(Request $request, string $intended): ?RedirectResponse
    {
        // The brand-wide question, which is what this gate has always asked:
        // it is about a text somebody owes before *any* purchase, not about
        // the texts this particular one is under.
        $outstandingUrl = $this->consentSlots->outstandingUrl($this->consentSlots->contributions());

        if ($outstandingUrl === null) {
            return null;
        }

        $request->session()->put('url.intended', $intended);

        return redirect()->to($outstandingUrl);
    }

    /**
     * The account step one recorded for this cart, or null — nothing on
     * record, or an account that is no longer offered (one disconnected
     * between the two steps). Null sends the payer back to the cart rather
     * than resolving a list against a provider they did not pick.
     *
     * @param  Collection<int, CartLine>|null  $lines
     */
    private function confirmedAccountFor(Request $request, Cart $cart, ?Collection $lines = null): ?SettlementAccount
    {
        $chosen = $this->rememberedAccountId($request, self::CHOICE_SCOPE, (string) $cart->getKey());

        if ($chosen === null) {
            return null;
        }

        return $this->offeredAccountFor($chosen, $this->offeredAccounts($cart->brand_id, $cart, $lines));
    }

    /**
     * Step one recorded the invoice (#619), and the lines still allow it —
     * a line added since that does not list invoice sends the payer back to
     * the list.
     *
     * @param  Collection<int, CartLine>  $lines
     */
    private function choseInvoice(Request $request, Cart $cart, Collection $lines): bool
    {
        return $this->isInvoiceChoice($this->rememberedAccountId($request, self::CHOICE_SCOPE, (string) $cart->getKey()))
            && $this->offered->offersInvoiceForCart($cart, $lines);
    }

    /**
     * Step one recorded "no payment needed" (spec §8) — the `none` choice a
     * €0 cart makes instead of an account.
     */
    private function choseNoPayment(Request $request, Cart $cart): bool
    {
        return $this->rememberedAccountId($request, self::CHOICE_SCOPE, (string) $cart->getKey()) === self::NO_PAYMENT;
    }

    /** A non-empty cart whose priced total is €0 (spec §8). */
    private function cartIsFree(Cart $cart): bool
    {
        return $cart->lines()->exists()
            && bccomp($this->cartPricing->price($cart)->calculation->totalGross, '0', 2) <= 0;
    }

    /**
     * The codes dropped from this cart that the buyer has not yet seen, with
     * their reasons (#443). Pricing removes a dead code on the first read, so
     * a GET that is not a real page view — an Inertia prefetch, a second tab —
     * would swallow the reason. Every drop is parked in the session and only
     * a real (non-prefetch) render clears it.
     *
     * @return list<array{code: string, refusal: CouponRefusal}>
     */
    private function droppedNotice(Request $request, Cart $cart, PricedCart $priced): array
    {
        $key = 'commerce.cart.'.$cart->getKey().'.dropped';
        $notice = [];

        foreach ($request->session()->get($key, []) as $entry) {
            $notice[$entry['code']] = CouponRefusal::from($entry['refusal']);
        }

        foreach ($priced->dropped as $dropped) {
            $notice[$dropped['code']] = $dropped['refusal'];
        }

        if ($request->header('Purpose') === 'prefetch') {
            $request->session()->put($key, array_map(
                static fn (string $code, CouponRefusal $refusal): array => ['code' => $code, 'refusal' => $refusal->value],
                array_keys($notice),
                array_values($notice),
            ));

            // The prefetched response is cached by the client and shown on
            // the click without a new request: it carries no notice, so the
            // first real render shows it exactly once.
            return [];
        }

        $request->session()->forget($key);

        return array_map(
            static fn (string $code, CouponRefusal $refusal): array => ['code' => $code, 'refusal' => $refusal],
            array_keys($notice),
            array_values($notice),
        );
    }

    /**
     * Landing on step one, or finishing, clears both halves of what step one
     * collected (D-CPL-07).
     */
    private function forgetCheckoutState(Request $request, Cart $cart): void
    {
        $this->forgetAccountChoice($request, self::CHOICE_SCOPE, (string) $cart->getKey());
        $this->forgetBilling($request, self::CHOICE_SCOPE, (string) $cart->getKey());
    }

    /**
     * The payer's own open cart, or null — the cart page's empty state
     * when there is none. `MyCartQuery` shows a payer only their own
     * cart, so another payer's cart on this same brand never resolves here.
     *
     * Open only. A cart already `checked_out` is not shown here even while
     * its hold is alive (review 6 finding 1): this page's quantity and
     * remove controls resolve through `cartLineFor()`, which needs an open
     * cart, and rendering a state whose own controls 404 is worse than
     * rendering the empty state. Re-paying such an order is order-scoped
     * instead — `CheckoutController::showOrder()` and `/pay/order/{order}`
     * (#5).
     */
    private function openCartFor(): ?Cart
    {
        return $this->dispatcher->query(MyCartQuery::class)->first();
    }

    /**
     * Checkout also accepts a cart already `checked_out` — a double-submit
     * or a retried request must still find the cart `PlaceOrderFromCart`'s
     * own idempotent branch resumes, not 404 the second attempt.
     */
    private function cartForCheckout(): Cart
    {
        return $this->dispatcher->query(MyCartQuery::class, true)->firstOrFail();
    }

    /**
     * The `{line}` param resolved through the payer's own open cart —
     * never a bare `CartLine::findOrFail()`, which would let another
     * payer's line resolve on this brand.
     */
    private function cartLineFor(string $line): CartLine
    {
        $cart = $this->dispatcher->query(MyCartQuery::class)->firstOrFail();

        return $cart->lines()->findOrFail($line);
    }

    /**
     * The same resolution for the undo route (#219), through the other
     * side of the `removed_at` filter: only a line the payer removed and
     * has not yet lost can be put back.
     */
    private function removedCartLineFor(string $line): CartLine
    {
        $cart = $this->dispatcher->query(MyCartQuery::class)->firstOrFail();

        return $cart->removedLines()->findOrFail($line);
    }

    /**
     * Every account the payer may choose from (ADR-0046, ADR-0071) as a display
     * list from the cache, no credentials (0.24.2 A5), same
     * predicate as `CheckoutController::offeredAccounts()`. With a cart in
     * hand, `on_site` drops out when every live line is a shop product
     * (spec §2.3), and `bank_transfer` when its goods are collected at an
     * event too soon for one (D-COM-35); without one (an empty cart page) the
     * brand's full list.
     *
     * @param  Collection<int, CartLine>|null  $lines
     * @param  SupportCollection<string, ProductVariant>|null  $variants  the lines' variants with products, when already loaded
     * @return Collection<int, SettlementAccount>
     */
    private function offeredAccounts(string $brandId, ?Cart $cart = null, ?Collection $lines = null, ?SupportCollection $variants = null): Collection
    {
        return $cart === null ? $this->offered->displayForBrand($brandId) : $this->offered->displayForCart($cart, $lines, $variants);
    }
}

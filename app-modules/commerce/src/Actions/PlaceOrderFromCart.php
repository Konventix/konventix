<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Actions\Concerns\GuardsPreOrderDeadline;
use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Coupons\PricedCart;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\CartCheckedOut;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Exceptions\CouponRefusedException;
use Konventix\Commerce\Exceptions\FulfillmentRefusedException;
use Konventix\Commerce\Exceptions\OrderNotAwaitingPaymentException;
use Konventix\Commerce\Exceptions\PreOrderClosedException;
use Konventix\Commerce\Fulfillment\CartFulfillment;
use Konventix\Commerce\Fulfillment\CheckedFulfillment;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\OrderEventLink;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\NoPaymentSettlementAdapter;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\ProvidesDeferredSettlement;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Tax\GermanVat;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Operators\OperatorSettings;
use LogicException;

/**
 * Turns a cart into one order, `settles_type = 'cart'` (ADR-0047 point 4):
 * one checkout settles a mix of products and registrations, each order
 * line carrying `settles_kind`/`settles_ref` from its cart line so a later
 * `OrderLineSettled` (`RecordPaymentSuccess`) knows which of them was paid.
 *
 * Guards, in order — every one of them throws `CartCheckoutRefusedException`,
 * never a raw `RuntimeException`, so the controller can catch exactly these
 * and nothing an adapter call raises: a checked-out cart with a still-pending
 * order reuses that order instead of placing a second one (idempotent — a
 * double-submit or a retried checkout must not fork the cart into two
 * orders); otherwise the cart must be `open` and non-empty, and the chosen
 * account must be live, offered (ADR-0046) and able to host a checkout page,
 * or to defer settlement to a person (ADR-0071), and — for on_site — not a
 * cart of shop products only (spec §2.3), and one that every line's list of
 * payment methods allows (ADR-0091 point 4: lines that share none are refused
 * with a sentence naming the items, D-COM-38),
 * checked *before* the order is created so an unreachable account never
 * leaves a stray pending order behind — a later retry with a good account
 * still finds nothing to reuse, since no order was ever placed. One guard
 * is not of that family: `guardBillingAddress()` (#4) refuses a checkout
 * whose computed gross exceeds `GermanVat::requiresBillingAddress()` and
 * carries no postal address, and it throws `ValidationException` on the
 * address fields themselves rather than `CartCheckoutRefusedException` —
 * a missing address is a form error to fix, not a checkout refused outright.
 *
 * **The sales window is deliberately NOT re-checked here** (#218, fix round
 * 1). A registration line is only ever placed while its sale is open
 * (`PlaceRegistrationLineInCart`), and the registration it settles already
 * exists and already holds its quota. Refusing the checkout of a line that
 * was placed legitimately would leave the payer owing something they cannot
 * pay — the same reasoning that leaves the resumed-order branch below
 * unguarded — and it would fire on the helpful case too: an operator who
 * extends `sales_end` for stragglers would see every cart placed before the
 * edit refuse with a 409 nobody can explain, because the line's window is a
 * snapshot no later edit reaches. The cart's own hold (twenty minutes, plus
 * a sixty-minute checkout grace) is what bounds a line's life; `ExpireCarts`
 * enforces it. The snapshot on the line stays for audit and reconciliation
 * only — nothing renders it.
 *
 * **The pre-order deadline, unlike the sales window above, is checked here**
 * (D-COM-33): a product line still in the cart after its product's deadline
 * (its own, else its category's default) refuses the checkout with
 * `PreOrderClosedException`, before the order exists. The deadline is the
 * operator's promise about when the goods can be got ready; a cart held past
 * it must not turn into an order. A resumed pending order is not checked
 * again, for the reason the resumed branch is not guarded elsewhere: it was
 * placed legitimately and the payer owes it.
 *
 * **The fulfillment rule, unlike the sales window, is checked here too**
 * (F5b, D-COM-21, ADR-0087): the cart's live lines must name one fulfillment
 * target (the registration form may have placed a ticket beside goods), and
 * for `pickup_at_event` the event must still have its one pickup point and
 * the payer must still hold a valid ticket to it — asked again of
 * `TicketHolding` now, because a ticket may have been revoked while the goods
 * sat in the cart. A refusal is `FulfillmentRefusedException`, before the
 * order exists. The order carries the type (`fulfillment_type`), the event
 * (`event_id`, the product's event) and the ticket the payer held
 * (`admission_id`); a product order of another type takes `event_id` from
 * its products' event the way a registration order takes it from its
 * registrations (`OrderEventLink`).
 *
 * **Deposit lines (D-COM-26).** A product line whose cart line carries a
 * deposit gets a second order line right after it — label "Deposit — …", the
 * same quantity, the goods' tax class, `settles_kind = 'deposit'` and the
 * variant id as `settles_ref`. `CartPricing` calculates them behind the goods
 * (`PricedCart::depositKeys`) from the gross deposit (D-COM-34: the line's
 * gross is quantity × the deposit, its net and tax taken out of that), this
 * Action only writes them; the invoice
 * renders order lines, so the Pfand appears on it, in the same gapless
 * series, with no special case.
 *
 * **The return URL is a `Closure(Order): string`, not a string** (bugfix
 * round 2026-09-21, Task 3): the page every adapter sends the payer back to
 * — for success, cancel and failure alike, that is the `ProvidesHostedCheckout`
 * contract — is the *order's* own page, and the order does not exist when
 * the controller calls this. `sendToProvider()` resolves it once the order
 * is placed or reused. The cart page it used to be is `checked_out` by the
 * time the payer returns and greeted them with "Your cart is empty".
 *
 * `CartPricing::price()` runs with no billing party at all
 * (`billingVatId`/`billingCountryCode` both null): a cart has no invoice
 * recipient the way an `invoice`-settled registration does, so this always
 * resolves ADR-0030's domestic-standard treatment (or the operator's own
 * §19 election) — never reverse charge. `startCheckout()` runs outside the
 * transaction that creates the order: the PSP call is a side effect, not a
 * domain write, and a failure there must not roll back a real order that
 * a retried checkout can still pay through the idempotent branch above.
 *
 * **The before-provider hook** (#192): `handle()` takes an optional
 * `Closure(Order): void` and runs it once the order is placed or reused,
 * immediately before `sendToProvider()`. This is where the cart controller
 * records the payer's declaration, because the declaration names the order
 * and the order does not exist earlier. It runs outside the order
 * transaction, so a listener failure cannot roll back a placed order. It
 * runs before the adapter call, so a provider failure never loses the
 * record. A checkout refused before any order exists (a closed cart, an
 * account no longer offered, a missing billing address) records no
 * declaration, because nothing was authorised.
 *
 * **The checkout grace window** (fix round 1): moving the cart to
 * `checked_out` also resets `expires_at` to `Cart::CHECKOUT_GRACE_MINUTES`
 * out — the twenty-minute shopping reservation and the sixty-minute
 * checkout grace are the same column, reused rather than duplicated, since
 * a cart is never both at once. `ExpireCarts`' second pass is what acts on
 * that deadline: an abandoned hosted checkout (closed tab, expired PSP
 * session) must not hold stock and registration lines forever.
 *
 * **Coupons (spec §6–§8, ADR-0079).** The cart is priced once, through
 * `CartPricing` — the same pricer the cart and confirm pages ran. A code that
 * went invalid since the confirm page refuses the checkout
 * (`CouponRefusedException`, the controller sends the buyer back to the cart);
 * the applied codes are reserved inside the order transaction under the
 * coupon → code lock (`ReserveCouponRedemptions`). A cart whose total is €0
 * settles without a provider: the account is not consulted, a 0.00 `none`
 * payment is written and settled at once through `RecordPaymentSuccess`, so
 * `OrderPaid` and `OrderLineSettled` fire as for any paid order, and the buyer
 * lands on the order page. The before-provider hook still runs first, so the
 * payer's declaration is recorded for a free order too (D-CPN-12).
 *
 * **Invoice as the route** (ADR-0091 point 2, D-COM-36, #619): `$route` may
 * be `InvoiceRoute` instead of an account when every live line lists invoice
 * (`OfferedSettlementAccounts::offersInvoiceForCart()`, re-asked here before
 * the order exists). The billing party must then carry a complete postal
 * address whatever the total (`InvoiceRoute::guardBillingParty()`, the
 * `guardBillingAddress()` shape); the order is placed as for any route, and
 * where a provider would be called `StartInvoiceSettlement` issues the
 * Rechnung with the lines' shortest terms and emits the deferred events —
 * outside the placement transaction like a provider call, so a failure there
 * leaves a pending order the retried checkout invoices through the reuse
 * branch. The payer lands on the order page; no payment row is written, and
 * the invoice keeps the order off the checkout-grace sweep (`ExpireCarts`).
 * The cart's tax treatment is not recomputed from the party: the organisation
 * and VAT id the payer may give are printed on the Rechnung, ADR-0030's
 * domestic treatment stands as for every cart.
 */
final class PlaceOrderFromCart implements AuthorizesRows, AuthorizingAction
{
    use ChecksPayer;
    use GuardsPreOrderDeadline;

    private const string SETTLES_CART = 'cart';

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $cart = $arguments[0] ?? null;

        return $cart instanceof Cart && $this->mayActAsPayer($actor, (string) $cart->payer_user_id);
    }

    public function __construct(
        private readonly OperatorSettings $operatorSettings,
        private readonly SettlementAdapterRegistry $registry,
        private readonly OfferedSettlementAccounts $offered,
        private readonly CartPricing $cartPricing,
        private readonly ReserveCouponRedemptions $reserveCoupons,
        private readonly NoPaymentSettlementAdapter $noPayment,
        private readonly RecordPaymentSuccess $recordPaymentSuccess,
        private readonly CartFulfillment $fulfillment,
        private readonly StartInvoiceSettlement $startInvoice,
    ) {}

    /**
     * @param  SettlementAccount|InvoiceRoute|null  $account  the route: an account, the invoice (#619), or null only for a €0 cart (spec §8)
     * @param  Closure(Order): string  $returnUrl  Where the provider sends the payer back to, built from the placed (or reused) order
     * @param  (Closure(Order): void)|null  $beforeProvider  Runs with the placed (or reused) order right before the provider is called (see class docblock)
     *
     * @throws CouponRefusedException
     * @throws FulfillmentRefusedException
     * @throws PreOrderClosedException
     */
    public function handle(Cart $cart, SettlementAccount|InvoiceRoute|null $account, Closure $returnUrl, BillingPartyData $billingParty, ?Closure $beforeProvider = null): CheckoutRedirect
    {
        $reusableOrder = $this->reusableCheckedOutOrder($cart);

        if ($reusableOrder !== null) {
            $cart->forceFill(['expires_at' => now()->addMinutes(Cart::CHECKOUT_GRACE_MINUTES)])->save();

            // A €0 order whose settlement did not finish the first time.
            if (self::isFree($reusableOrder->total_gross)) {
                $beforeProvider?->__invoke($reusableOrder);

                return $this->settleWithoutPayment($reusableOrder, $returnUrl);
            }

            // Its own lookup — this branch never shares the guard call below.
            $offered = $account instanceof InvoiceRoute
                ? $this->guardInvoiceOffered($cart)
                : $this->guardAccountOffered($cart, $this->requireAccount($account));

            $beforeProvider?->__invoke($reusableOrder);

            return $offered instanceof InvoiceRoute
                ? $this->settleByInvoice($reusableOrder, $billingParty, $returnUrl)
                : $this->sendToProvider($offered, $reusableOrder, $returnUrl);
        }

        if (! $cart->isOpen()) {
            throw CartCheckoutRefusedException::cartNotOpen($cart->id);
        }

        // #219's undo window ends here for anything still in it: paying for
        // what is left is the buyer saying they meant it. In its own
        // transaction, before the order's — see `ResolveRemovedCartLines`
        // for why the two are not merged (#233's lock order).
        app(ResolveRemovedCartLines::class)->handle($cart);

        $lines = $cart->lines()->get();

        if ($lines->isEmpty()) {
            throw CartCheckoutRefusedException::cartEmpty($cart->id);
        }

        $variants = $this->fulfillment->variantsFor($cart, $lines);

        $this->guardPreOrdersOpen($variants);

        // ADR-0087: one fulfillment target, and the goods behind it still
        // orderable by this payer — the ticket asked again, now.
        $fulfillment = $this->fulfillment->forCheckout($cart, $lines, $variants);

        // The confirm page's arithmetic, once more and for real. A code that
        // went invalid since then refuses the checkout instead of silently
        // charging the buyer more (spec §6).
        $priced = $this->cartPricing->price($cart, liveLines: $lines);
        $this->guardNoCodeDropped($priced);

        // Vetted before the order exists (see class docblock) — unless there
        // is nothing to pay, when no account is consulted at all.
        if (self::isFree($priced->calculation->totalGross)) {
            $offered = null;
        } elseif ($account instanceof InvoiceRoute) {
            $offered = $this->guardInvoiceOffered($cart, $lines);
        } else {
            $offered = $this->guardAccountOffered($cart, $this->requireAccount($account), $lines);
        }

        $order = DB::transaction(fn (): Order => $this->placeOrder(
            $cart,
            $lines,
            $billingParty,
            match (true) {
                $offered === null => SettlementAccount::PROVIDER_NONE,
                $offered instanceof InvoiceRoute => InvoiceRoute::KEY,
                default => $offered->provider,
            },
            $priced,
            $fulfillment,
            $variants,
        ));

        $beforeProvider?->__invoke($order);

        if ($offered === null) {
            return $this->settleWithoutPayment($order, $returnUrl);
        }

        if ($offered instanceof InvoiceRoute) {
            return $this->settleByInvoice($order, $billingParty, $returnUrl);
        }

        return $this->sendToProvider($offered, $order, $returnUrl);
    }

    /**
     * @param  Collection<int, CartLine>  $lines
     * @param  string  $settlementProvider  the chosen account's provider (`none` for a €0 cart, `invoice` for the invoice route), carried on OrderPlaced
     * @param  Collection<string, ProductVariant>  $variants  the variants behind the product lines, products loaded
     */
    private function placeOrder(Cart $cart, Collection $lines, BillingPartyData $billingParty, string $settlementProvider, PricedCart $priced, CheckedFulfillment $fulfillment, Collection $variants): Order
    {
        $calculation = $priced->calculation;

        if (count($calculation->lines) !== $lines->count() + count($priced->depositKeys)) {
            throw new LogicException("Cart [{$cart->id}] was priced with a different set of lines than it holds.");
        }

        // #619: an invoice needs the full address whatever the total.
        if ($settlementProvider === InvoiceRoute::KEY) {
            InvoiceRoute::guardBillingParty($billingParty);
        }

        $this->guardBillingAddress($calculation->totalGross, $billingParty);

        $order = new Order([
            'settles_type' => self::SETTLES_CART,
            'settles_id' => $cart->id,
            // #359 (R3/R7): the one event all registration lines and all
            // products naming one share, else null; a pickup order's event
            // is its products' (F5b, ADR-0087).
            'event_id' => $fulfillment->eventId ?? OrderEventLink::eventIdFor(
                $lines->filter(fn (CartLine $line): bool => $line->kind === CartLineKind::Registration)
                    ->map(fn (CartLine $line): string => $line->ref_id),
                $variants->map(fn (ProductVariant $variant): ?string => $variant->product->event_id),
            ),
            'fulfillment_type' => $fulfillment->type,
            'admission_id' => $fulfillment->admissionId,
            'request_key' => $cart->id,
            'payer_user_id' => $cart->payer_user_id,
            // ADR-0048: a cart order needs a billing party too — always the
            // payer's account identity, plus a postal address whenever the
            // computed gross demands one (`guardBillingAddress()` below, #4;
            // `BillingPartyData::ofAccount`'s own docblock).
            'billing_party' => $billingParty,
            'status' => OrderStatus::Pending,
            'currency' => $this->operatorSettings->currencyForBrand($cart->brand_id),
            'total_net' => $calculation->totalNet,
            'total_tax' => $calculation->totalTax,
            'total_gross' => $calculation->totalGross,
            'tax_treatment' => $calculation->treatment,
            // Inert for a cart order — it is never invoiced — kept at the
            // shop's own gross-inclusive display default.
            'price_display' => 'gross',
        ]);
        // brand_id from the cart, not ambient context (ADR-0010).
        $order->brand_id = $cart->brand_id;
        $order->save();

        $orderLineIdsByKey = [];
        $depositOffsets = array_flip($priced->depositKeys);
        $position = 0;

        foreach ($calculation->lines as $index => $calculatedLine) {
            // The deposit lines follow the goods in the calculation; they are
            // written beside their goods line below, not here.
            if ($index >= $lines->count()) {
                break;
            }

            $cartLine = $lines[$index];

            $orderLine = $order->lines()->make([
                'position' => ++$position,
                'label' => $calculatedLine->label,
                'settles_kind' => $cartLine->kind->value,
                'settles_ref' => $cartLine->ref_id,
                'quantity' => $calculatedLine->quantity,
                'unit_amount_net' => $calculatedLine->unitAmountNet,
                'tax_class' => $calculatedLine->taxClass,
                'tax_rate' => $calculatedLine->taxRate,
                'line_net' => $calculatedLine->lineNet,
                'line_tax' => $calculatedLine->lineTax,
                'line_gross' => $calculatedLine->lineGross,
                // ADR-0066 D-CPL-06: the cart line's opaque bag travels on
                // to the order line, so the confirmation step resolves the
                // same texts whichever path placed the order. Null for a
                // product line and for every line placed before the column
                // existed — there was no backfill.
                'binding_context' => $cartLine->binding_context,
                // ADR-0091 point 5: what the line allowed travels on, so the
                // pay pages of this order offer what the checkout offered
                // (#618). Null on a product line — no narrowing.
                'payment_methods' => $cartLine->payment_methods,
                'default_payment_method' => $cartLine->default_payment_method,
                'terms_days' => $cartLine->terms_days,
            ]);
            $orderLine->brand_id = $cart->brand_id;
            $orderLine->save();
            $orderLineIdsByKey[(string) $cartLine->getKey()] = (string) $orderLine->getKey();

            $depositOffset = $depositOffsets[(string) $cartLine->getKey()] ?? null;

            if ($depositOffset !== null) {
                $deposit = $calculation->lines[$lines->count() + $depositOffset];

                $depositLine = $order->lines()->make([
                    'position' => ++$position,
                    'label' => $deposit->label,
                    'settles_kind' => OrderLine::KIND_DEPOSIT,
                    'settles_ref' => $cartLine->ref_id,
                    'quantity' => $deposit->quantity,
                    'unit_amount_net' => $deposit->unitAmountNet,
                    'tax_class' => $deposit->taxClass,
                    'tax_rate' => $deposit->taxRate,
                    'line_net' => $deposit->lineNet,
                    'line_tax' => $deposit->lineTax,
                    'line_gross' => $deposit->lineGross,
                    'binding_context' => null,
                ]);
                $depositLine->brand_id = $cart->brand_id;
                $depositLine->save();
            }
        }

        // Spec §7: the use is taken here, under lock, inside the order's
        // transaction — and before `OrderPlaced`, whose confirmation mail
        // prints the allowances this writes.
        $this->reserveCoupons->handle($order, $priced->pricing, $priced->appliedCodes, $orderLineIdsByKey);

        $cart->forceFill([
            'status' => CartStatus::CheckedOut,
            'checked_out_order_id' => $order->id,
            // The checkout grace window starts now (Cart::CHECKOUT_GRACE_MINUTES,
            // fix round 1) — reusing `expires_at` rather than a second column,
            // since a cart is never simultaneously shopping and checking out.
            'expires_at' => now()->addMinutes(Cart::CHECKOUT_GRACE_MINUTES),
        ])->save();

        event(new CartCheckedOut(
            cartId: $cart->id,
            brandId: $cart->brand_id,
            payerUserId: $cart->payer_user_id,
            orderId: $order->id,
            checkedOutAt: now()->toIso8601String(),
        ));

        event(new OrderPlaced(
            orderId: $order->id,
            brandId: $cart->brand_id,
            settlesType: self::SETTLES_CART,
            settlesId: $cart->id,
            totalNet: $calculation->totalNet,
            totalGross: $calculation->totalGross,
            currency: $order->currency,
            placedAt: now()->toIso8601String(),
            settlementProvider: $settlementProvider,
        ));

        return $order;
    }

    /**
     * D-COM-33: no product line of the cart may be past its pre-order
     * deadline. The variants come with their products and categories, read
     * once for this guard and the fulfillment one (`CartFulfillment::variantsFor()`).
     *
     * @param  Collection<string, ProductVariant>  $variants
     *
     * @throws PreOrderClosedException
     */
    private function guardPreOrdersOpen(Collection $variants): void
    {
        foreach ($variants as $variant) {
            $this->guardPreOrderOpen($variant->product);
        }
    }

    /**
     * A cart already `checked_out` reuses its order as long as that order
     * is still `pending` — an already-paid or already-refunded one has
     * nothing left to check out into (ADR-0047 point 4, idempotent replay).
     */
    private function reusableCheckedOutOrder(Cart $cart): ?Order
    {
        if ($cart->status !== CartStatus::CheckedOut || $cart->checked_out_order_id === null) {
            return null;
        }

        $order = Order::withoutBrandScope()->whereKey($cart->checked_out_order_id)->first();

        return $order !== null && $order->status === OrderStatus::Pending ? $order : null;
    }

    /**
     * @param  numeric-string  $totalGross
     */
    private static function isFree(string $totalGross): bool
    {
        return bccomp($totalGross, '0', 2) <= 0;
    }

    private function requireAccount(?SettlementAccount $account): SettlementAccount
    {
        return $account ?? throw CartCheckoutRefusedException::paymentNeeded();
    }

    /**
     * `CartPricing` re-validates every applied code and drops the ones that
     * no longer hold. On the cart page that is a notice; here it would be a
     * higher price than the confirm page showed, so it is a refusal.
     */
    private function guardNoCodeDropped(PricedCart $priced): void
    {
        $dropped = $priced->dropped[0] ?? null;

        if ($dropped !== null) {
            throw new CouponRefusedException($dropped['code'], $dropped['refusal']);
        }
    }

    /**
     * Spec §8: the 0.00 `none` payment, settled at once through the one
     * success path — `OrderPaid`, `OrderLineSettled`, the Rechnung, the
     * coupon use spent (Task 6) all follow from it. Outside the placement
     * transaction like a provider call: a failure here leaves a pending
     * €0 order a retried checkout settles through the reuse branch.
     *
     * @param  Closure(Order): string  $returnUrl
     */
    private function settleWithoutPayment(Order $order, Closure $returnUrl): CheckoutRedirect
    {
        $payment = $this->noPayment->openPayment($order);
        $this->recordPaymentSuccess->handle($payment);

        return new CheckoutRedirect(paymentId: (string) $payment->getKey(), url: $returnUrl($order));
    }

    /**
     * §33 UStDV's small-amount exception stops applying above
     * `GermanVat::SMALL_AMOUNT_INVOICE_THRESHOLD_GROSS` — from there
     * §14 Abs. 4 UStG's full invoice needs the recipient's postal address,
     * and a cart checkout is the only place that address can still be
     * collected before the order (and the PSP session) exists at all (#4).
     * `ValidationException` here, not `CartCheckoutRefusedException`: this
     * refuses one specific field, the same shape
     * `SubmitRegistration::guardBillingParty()` uses for the equivalent
     * check on an invoice-settled registration, so the checkout form shows
     * it the way it shows a missing account or an unaccepted contract.
     *
     * Checked against the computed gross, not a page-load estimate: a
     * cart's contents can still change between the cart page rendering a
     * total and this submit, in either direction — a line added since
     * pushes a small cart over the ceiling, a line removed drops a large
     * one back under it, and this reads the total this checkout actually
     * produced, not one the browser remembered.
     */
    private function guardBillingAddress(string $totalGross, BillingPartyData $billingParty): void
    {
        if (! GermanVat::requiresBillingAddress($totalGross) || $billingParty->hasPostalAddress()) {
            return;
        }

        $missing = array_keys(array_filter([
            'billingAddressLine' => $billingParty->addressLine === null,
            'billingPostalCode' => $billingParty->postalCode === null,
            'billingCity' => $billingParty->city === null,
            'billingCountryCode' => $billingParty->countryCode === null,
        ]));

        throw ValidationException::withMessages(array_fill_keys(
            $missing,
            __(
                'An order over :threshold € needs a billing address before it can be completed (§14 UStG) — the small-amount exception (§33 UStDV) stops here.',
                ['threshold' => GermanVat::SMALL_AMOUNT_INVOICE_THRESHOLD_GROSS],
            ),
        ));
    }

    /**
     * @param  Collection<int, CartLine>|null  $liveLines
     */
    private function guardAccountOffered(Cart $cart, SettlementAccount $account, ?Collection $liveLines = null): SettlementAccount
    {
        // The one fresh, complete row: it goes on to the adapter, so never the cache.
        $offered = SettlementAccount::liveAccountFor($cart->brand_id, (string) $account->id);

        if ($offered === null || ! $offered->isOffered()) {
            throw CartCheckoutRefusedException::accountNotOffered($account->id, $cart->brand_id);
        }

        if (! $this->offered->isPayerSelectable($offered)) {
            throw CartCheckoutRefusedException::noOnlinePayment();
        }

        // Spec §2.3: nothing to collect at an entrance for merchandise;
        // D-COM-35: no late transfer; ADR-0091 point 4: every line's list.
        if (! $this->offered->fitsCart($offered, $cart, $liveLines)) {
            // D-COM-38: when the lines leave nothing to pay by, the payer is
            // told which items to check out apart, not that one account is
            // not offered.
            $conflict = $this->offered->conflictForCart($cart, $liveLines);

            throw $conflict === null
                ? CartCheckoutRefusedException::accountNotOffered($account->id, $cart->brand_id)
                : CartCheckoutRefusedException::noSharedPaymentMethod($conflict);
        }

        return $offered;
    }

    /**
     * ADR-0091 point 4 (#619): invoice only while every live line lists it.
     * Lines that share nothing else are told which items to check out apart
     * (D-COM-38), as an account refusal is.
     *
     * @param  Collection<int, CartLine>|null  $liveLines
     */
    private function guardInvoiceOffered(Cart $cart, ?Collection $liveLines = null): InvoiceRoute
    {
        if ($this->offered->offersInvoiceForCart($cart, $liveLines)) {
            return new InvoiceRoute;
        }

        $conflict = $this->offered->conflictForCart($cart, $liveLines);

        throw $conflict === null
            ? CartCheckoutRefusedException::invoiceNotOffered($cart->brand_id)
            : CartCheckoutRefusedException::noSharedPaymentMethod($conflict);
    }

    /**
     * The invoice route's "provider call" (#619): the Rechnung and the
     * deferred events (`StartInvoiceSettlement`), then the order's own page.
     * A sweep that cancelled the order in between is the same refusal a
     * deferred start meets.
     *
     * @param  Closure(Order): string  $returnUrl
     */
    private function settleByInvoice(Order $order, BillingPartyData $billingParty, Closure $returnUrl): CheckoutRedirect
    {
        try {
            $this->startInvoice->handle($order, $billingParty);
        } catch (OrderNotAwaitingPaymentException) {
            throw CartCheckoutRefusedException::orderNoLongerAwaitingPayment();
        }

        return new CheckoutRedirect(paymentId: null, url: $returnUrl($order));
    }

    /**
     * @param  Closure(Order): string  $returnUrl
     */
    private function sendToProvider(SettlementAccount $offered, Order $order, Closure $returnUrl): CheckoutRedirect
    {
        $adapter = $this->registry->forProvider($offered->provider);

        // ADR-0071: a deferred provider writes its pending row and sends the
        // payer to the order page; the return URL is a hosted provider's
        // concern only.
        // A sweep may cancel the order between its placement (or reuse)
        // and this call; the start refuses under its lock, and the payer
        // reads the refusal rather than a 500 (final review M3, #357).
        if ($adapter instanceof ProvidesDeferredSettlement) {
            try {
                return $adapter->startSettlement($offered, $order);
            } catch (OrderNotAwaitingPaymentException) {
                throw CartCheckoutRefusedException::orderNoLongerAwaitingPayment();
            }
        }

        // guardAccountOffered() already vetted the account — unreachable in
        // practice, but narrows the type for PHPStan.
        if (! $adapter instanceof ProvidesHostedCheckout) {
            throw CartCheckoutRefusedException::noOnlinePayment();
        }

        // Deliberately uncaught by this Action: a real adapter failure past
        // this point is not a domain refusal (see class docblock).
        return $adapter->startCheckout($offered, $order, $returnUrl($order));
    }
}

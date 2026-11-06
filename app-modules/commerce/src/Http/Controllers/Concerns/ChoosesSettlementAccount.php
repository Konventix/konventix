<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\CheckoutConsentSlots;
use Konventix\Commerce\Settlement\InvoiceRoute;

/**
 * The two-step checkout's shared machinery (ADR-0066 §6.3, D-CPL-07):
 * remembering which payment method the payer chose in step one, and
 * building the context step two resolves its legal texts from.
 *
 * **A method key, not an account.** Since ADR-0091 step one is one choice
 * list with a default ticked (`DefaultPaymentMethod`) and one Continue, and
 * what the payer picks is a *method key*: the id of an offered
 * `SettlementAccount`, `none` for a cart a coupon made free (the cart
 * only), or `invoice` (`InvoiceRoute::KEY`, #619) where every line allows
 * it. The key is remembered per
 * checkout target, and step two and the start both resolve it against the
 * offer **as it stands then** (`offeredAccountFor()`): a key that is no
 * longer offered — an account disconnected between the steps, a cart whose
 * lines changed — resolves to nothing and sends the payer back to the list,
 * never to a provider they did not pick. A posted
 * key is only ever a claim about the offer, so a manipulated one is refused
 * the way any other rejected field is.
 *
 * **Why two steps at all.** The texts that apply may depend on the provider
 * — "our Stripe addendum, but only at the big event" is expressible — so the
 * provider is chosen first and the texts are shown after. A payer may not be
 * held to have agreed to a list they never saw, which is also why going back
 * to step one clears the choice: a new choice re-resolves the list, and an
 * acceptance made against the old one is gone with the page that carried it.
 *
 * **Where the choice lives.** In the session, keyed per checkout target,
 * rather than in a column on `orders`. The cart path has no order yet when
 * step one happens (ADR-0047 point 3 — the order is placed at the end of
 * step two), so a column could not serve both paths, and two mechanisms for
 * one decision is how the cart checkout and the pay page drift apart. The
 * choice is not a declaration of anything and survives nothing: it is
 * forgotten when the payer lands on step one again, and when the checkout
 * starts.
 *
 * The acceptance itself is never stored here. It is a field of the POST that
 * starts the checkout, validated against the remembered provider, so there
 * is no state in which the server believes somebody accepted something.
 *
 * **The billing fields** step one may carry ride the session beside the
 * choice, under the same target key, for the same reason: the cart has no
 * order to write them to yet, and step two is about the documents and the
 * money, not about typing an address again. The cart asks for an address
 * where its total needs one (#4) and both pages where invoice is chosen
 * (#619), which also takes an optional organisation and VAT id for the
 * Rechnung.
 */
trait ChoosesSettlementAccount
{
    private const string ACCOUNT_CHOICE_SESSION = 'commerce.checkout.account';

    private const string BILLING_CHOICE_SESSION = 'commerce.checkout.billing';

    /**
     * The session key for one checkout target — an order, or a cart.
     */
    private function accountChoiceKey(string $scope, string $id): string
    {
        return self::ACCOUNT_CHOICE_SESSION.'.'.$scope.'.'.$id;
    }

    /**
     * The method key step one posted, as a claim and nothing more: its shape
     * is checked here (one account id, or `invoice` — hence a short string
     * and not a ULID), whether the offer holds it is `offeredAccountFor()`'s
     * question, and the invoice's `OfferedSettlementAccounts::offersInvoiceFor…()`.
     */
    private function postedChoiceKey(Request $request): string
    {
        /** @var array{account: string} $validated */
        $validated = $request->validate(['account' => ['required', 'string', 'max:32']]);

        return $validated['account'];
    }

    /**
     * The offered account a method key names, or null: no key on record, or
     * one the offer does not hold (the account is not live, not this brand's,
     * not allowed by the lines, not in the choice list the payer was shown).
     *
     * @param  SupportCollection<int, SettlementAccount>  $accounts  the offer, as the caller computed it just now
     */
    private function offeredAccountFor(?string $key, SupportCollection $accounts): ?SettlementAccount
    {
        return $key === null ? null : $accounts->firstWhere('id', $key);
    }

    private function rememberedAccountId(Request $request, string $scope, string $id): ?string
    {
        $value = $request->session()->get($this->accountChoiceKey($scope, $id));

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function rememberAccountId(Request $request, string $scope, string $id, string $accountId): void
    {
        $request->session()->put($this->accountChoiceKey($scope, $id), $accountId);
    }

    /**
     * Landing on step one, or finishing, clears the choice — and with it the
     * acceptance, which only ever existed as a tick on the page that choice
     * produced (D-CPL-07).
     */
    private function forgetAccountChoice(Request $request, string $scope, string $id): void
    {
        $request->session()->forget($this->accountChoiceKey($scope, $id));
    }

    /**
     * Whether a method key is the invoice (#619) — no account, the order's
     * route is its Rechnung (`InvoiceRoute`).
     */
    private function isInvoiceChoice(?string $key): bool
    {
        return $key === InvoiceRoute::KEY;
    }

    /**
     * The billing fields step one may post, all optional here: which are
     * required is the route's question (`InvoiceRoute::guardBillingParty()`)
     * or the total's (`PlaceOrderFromCart::guardBillingAddress()`).
     *
     * @return array<string, list<string>>
     */
    private static function billingFieldRules(): array
    {
        return [
            'billingOrganizationName' => ['nullable', 'string', 'max:255'],
            'billingAddressLine' => ['nullable', 'string', 'max:255'],
            'billingPostalCode' => ['nullable', 'string', 'max:16'],
            'billingCity' => ['nullable', 'string', 'max:255'],
            'billingCountryCode' => ['nullable', 'string', 'size:2'],
            'billingVatId' => ['nullable', 'string', 'max:32'],
        ];
    }

    private function billingChoiceKey(string $scope, string $id): string
    {
        return self::BILLING_CHOICE_SESSION.'.'.$scope.'.'.$id;
    }

    /**
     * @param  array<string, mixed>  $validated  the request's fields, `billingFieldRules()` applied
     */
    private function rememberBilling(Request $request, string $scope, string $id, array $validated): void
    {
        $request->session()->put($this->billingChoiceKey($scope, $id), array_map(
            static fn (string $field): mixed => $validated[$field] ?? null,
            array_combine(array_keys(self::billingFieldRules()), array_keys(self::billingFieldRules())),
        ));
    }

    /**
     * What step one collected, every field defaulting to null — "present but
     * blank" is missing as far as `BillingPartyData::hasPostalAddress()` is
     * concerned (#4).
     *
     * @return array{billingOrganizationName: string|null, billingAddressLine: string|null, billingPostalCode: string|null, billingCity: string|null, billingCountryCode: string|null, billingVatId: string|null}
     */
    private function rememberedBilling(Request $request, string $scope, string $id): array
    {
        $stored = $request->session()->get($this->billingChoiceKey($scope, $id));

        return self::billingValues(is_array($stored) ? $stored : []);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{billingOrganizationName: string|null, billingAddressLine: string|null, billingPostalCode: string|null, billingCity: string|null, billingCountryCode: string|null, billingVatId: string|null}
     */
    private static function billingValues(array $fields): array
    {
        $value = static fn (mixed $raw): ?string => is_string($raw) && $raw !== '' ? $raw : null;

        return [
            'billingOrganizationName' => $value($fields['billingOrganizationName'] ?? null),
            'billingAddressLine' => $value($fields['billingAddressLine'] ?? null),
            'billingPostalCode' => $value($fields['billingPostalCode'] ?? null),
            'billingCity' => $value($fields['billingCity'] ?? null),
            'billingCountryCode' => $value($fields['billingCountryCode'] ?? null),
            'billingVatId' => $value($fields['billingVatId'] ?? null),
        ];
    }

    private function forgetBilling(Request $request, string $scope, string $id): void
    {
        $request->session()->forget($this->billingChoiceKey($scope, $id));
    }

    /**
     * The payer's billing party from their account and what step one
     * collected (ADR-0048). The organisation and the VAT id belong to the
     * invoice route only (#619): a card or transfer checkout stays the
     * account's name with an address where the total needs one, as before.
     *
     * @param  array{billingOrganizationName: string|null, billingAddressLine: string|null, billingPostalCode: string|null, billingCity: string|null, billingCountryCode: string|null, billingVatId: string|null}  $billing
     */
    private static function billingPartyOf(string $name, string $email, array $billing, bool $invoice): BillingPartyData
    {
        return BillingPartyData::ofAccount(
            $name,
            $email,
            $billing['billingAddressLine'],
            $billing['billingPostalCode'],
            $billing['billingCity'],
            $billing['billingCountryCode'],
            organizationName: $invoice ? $billing['billingOrganizationName'] : null,
            vatId: $invoice ? $billing['billingVatId'] : null,
        );
    }

    /**
     * What the consent slot resolves against for this order (D-CPL-06): the
     * union of its lines' opaque bags, plus the two facts Commerce owns.
     *
     * Nothing here reads a key's meaning. The bags were written by a
     * settlement request and are copied on.
     *
     * @return array<string, mixed>
     */
    private function bindingContextForOrder(Order $order, ?string $settlementProvider): array
    {
        return [
            'bindingContext' => CheckoutConsentSlots::unionOfBags(
                array_values($order->lines->map(
                    fn (OrderLine $line): ?array => $line->binding_context,
                )->all()),
            ),
            'settlementProvider' => $settlementProvider,
            'orderId' => (string) $order->getKey(),
            // D1 (#703): false only when every line is known to be goods.
            // A line without a kind (an invoice order a registration placed)
            // or of the registration kind is a ticket, or could be.
            'containsTicket' => ! $order->holdsOnlyGoods(),
        ];
    }

    /**
     * The same for a cart, which has no order id yet.
     *
     * @param  iterable<int, CartLine>  $lines
     * @return array<string, mixed>
     */
    private function bindingContextForCart(Cart $cart, iterable $lines, ?string $settlementProvider): array
    {
        $bags = [];
        $goodsOnly = true;
        $any = false;

        foreach ($lines as $line) {
            $bags[] = $line->binding_context;
            $any = true;
            $goodsOnly = $goodsOnly && $line->kind === CartLineKind::Product;
        }

        return [
            'bindingContext' => CheckoutConsentSlots::unionOfBags($bags),
            'settlementProvider' => $settlementProvider,
            'orderId' => null,
            // D1 (#703): the compliance slot shows the leisure-event
            // withdrawal sentence only when this is true; an empty cart is
            // not a reason to hide it.
            'containsTicket' => ! ($any && $goodsOnly),
        ];
    }
}

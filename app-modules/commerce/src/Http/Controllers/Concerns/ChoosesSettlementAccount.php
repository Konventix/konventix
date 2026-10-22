<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\CheckoutConsentSlots;

/**
 * The two-step checkout's shared machinery (ADR-0066 §6.3, D-CPL-07):
 * remembering which payment method the payer chose in step one, and
 * building the context step two resolves its legal texts from.
 *
 * **A method key, not an account.** Since ADR-0091 step one is one choice
 * list with a default ticked (`DefaultPaymentMethod`) and one Continue, and
 * what the payer picks is a *method key*: today the id of an offered
 * `SettlementAccount`, and `none` for a cart a coupon made free (the cart
 * only); `invoice` joins them when #619 offers it. The key is remembered per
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
 */
trait ChoosesSettlementAccount
{
    private const string ACCOUNT_CHOICE_SESSION = 'commerce.checkout.account';

    /**
     * The session key for one checkout target — an order, or a cart.
     */
    private function accountChoiceKey(string $scope, string $id): string
    {
        return self::ACCOUNT_CHOICE_SESSION.'.'.$scope.'.'.$id;
    }

    /**
     * The method key step one posted, as a claim and nothing more: its shape
     * is checked here (one account id, or `invoice` once it is offered — hence
     * a short string and not a ULID), whether the offer holds it is
     * `offeredAccountFor()`'s question.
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

        foreach ($lines as $line) {
            $bags[] = $line->binding_context;
        }

        return [
            'bindingContext' => CheckoutConsentSlots::unionOfBags($bags),
            'settlementProvider' => $settlementProvider,
            'orderId' => null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Targets\ProductTargetProvider;
use Konventix\Platform\Pricing\PaymentMethodKeys;

/**
 * Every account a payer may choose (ADR-0046, ADR-0071 point 1): live,
 * offered, and backed by an adapter that either hosts a checkout or defers
 * settlement to a person. The one answer the pay pages, the cart and
 * `PlaceOrderFromCart` read — before ADR-0071 each asked
 * `instanceof ProvidesHostedCheckout` on its own.
 *
 * Three narrowings. Each live line of a cart, or order, may list the payment
 * methods its ticket type allows (ADR-0091 point 4, D-COM-38,
 * `allowedPaymentMethods()`): the offer is the intersection of every list, a
 * null list — a product, a deposit, a type without one — narrowing nothing.
 * `invoice` is a key a list may hold but never an account, so a list only
 * ever keeps accounts out of the account offer; invoice is offered beside it
 * when every live line lists it (#619, `offersInvoiceForCart()`,
 * `offersInvoiceForOrder()`). `on_site` is not offered for a cart, or a cart order, whose live
 * lines are all shop products (spec §2.3) — there is nothing to collect at an
 * entrance for merchandise. `bank_transfer` is not offered for goods
 * collected at an event once a transfer could no longer be due by the day
 * before it (D-COM-35, `PickupTransferLimits`) — only the methods that settle
 * at once are. Removed lines (#219) do not count. Everything else is the
 * brand admin's switch.
 *
 * When the lists leave nothing of an offer the brand would otherwise make —
 * no account and no invoice — `conflictForCart()` says why, in a sentence that names the items
 * (`PaymentMethodConflict`) — a cart is one order with one route (ADR-0046,
 * ADR-0047 point 4), so the payer is asked to check the items out
 * separately. A brand with no account at all keeps ADR-0081 point 3's
 * sentence.
 *
 * Stateless apart from the registry; safe as a plain container resolution
 * under Octane.
 */
final class OfferedSettlementAccounts
{
    private const string SETTLES_CART = 'cart';

    public function __construct(
        private readonly SettlementAdapterRegistry $registry,
        private readonly SettlementAccountSnapshots $snapshots,
        private readonly PickupTransferLimits $transferLimits,
    ) {}

    public function isPayerSelectable(SettlementAccount $account): bool
    {
        if (! $account->isOffered()) {
            return false;
        }

        $adapter = $this->registry->forProvider($account->provider);

        return $adapter instanceof ProvidesHostedCheckout || $adapter instanceof ProvidesDeferredSettlement;
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function forBrand(string $brandId): Collection
    {
        return SettlementAccount::liveAccountsFor($brandId)
            ->filter(fn (SettlementAccount $account): bool => $this->isPayerSelectable($account))
            ->values();
    }

    /**
     * `forBrand()` for pages that only list and compare accounts, from the
     * cache. The accounts carry no credentials: never hand one to an adapter
     * (`PlaceOrderFromCart` reloads the chosen row).
     * `isPayerSelectable()`, and so `isOffered()`, runs now, not at cache time.
     *
     * @return Collection<int, SettlementAccount>
     */
    public function displayForBrand(string $brandId): Collection
    {
        return $this->snapshots->liveFor($brandId)
            ->filter(fn (SettlementAccount $account): bool => $this->isPayerSelectable($account))
            ->values();
    }

    /**
     * @param  Collection<int, CartLine>|null  $liveLines  the cart's lines when the caller has them
     * @param  SupportCollection<string, ProductVariant>|null  $variants  their variants with products, when the caller has them
     * @return Collection<int, SettlementAccount>
     */
    public function displayForCart(Cart $cart, ?Collection $liveLines = null, ?SupportCollection $variants = null): Collection
    {
        $lines = $this->liveLinesOf($cart, $liveLines);

        return $this->withExistingNarrowings($cart, $lines, $variants, $this->withoutDisallowedMethods($lines, $this->displayForBrand($cart->brand_id)));
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function forCart(Cart $cart): Collection
    {
        $lines = $this->liveLinesOf($cart, null);

        return $this->withExistingNarrowings($cart, $lines, null, $this->withoutDisallowedMethods($lines, $this->forBrand($cart->brand_id)));
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function forOrder(Order $order): Collection
    {
        $productsOnly = $this->orderIsProductsOnly($order);
        $accounts = $this->withoutOnSiteIf($productsOnly, $this->withoutDisallowedMethods($this->listedLinesOf($order), $this->forBrand($order->brand_id)));

        if (! $this->offersTransfer($accounts)) {
            return $accounts;
        }

        return $this->withoutTransferIf(
            ! $this->transferLimits->allowsTransfer((string) $order->brand_id, $this->transferLimits->forOrder($order)),
            $accounts,
        );
    }

    /**
     * Whether the late-transfer rule (D-COM-35) is what keeps a bank transfer
     * the brand offers out of a cart's offer — what the cart page tells the
     * buyer, from lists it already holds. A line whose own list leaves the
     * transfer out would keep it out anyway; the rule is not blamed then.
     *
     * @param  SupportCollection<int, SettlementAccount>  $brandAccounts  `displayForBrand()`
     * @param  SupportCollection<int, SettlementAccount>  $cartAccounts  `displayForCart()`
     * @param  Collection<int, CartLine>|null  $liveLines  the cart's lines, when the lists should be asked too
     */
    public function withholdsTransfer(SupportCollection $brandAccounts, SupportCollection $cartAccounts, ?Collection $liveLines = null): bool
    {
        if ($liveLines !== null && ! $this->linesAllow($liveLines->whereNull('removed_at'), SettlementAccount::PROVIDER_BANK_TRANSFER)) {
            return false;
        }

        return $this->offersTransfer($brandAccounts) && ! $this->offersTransfer($cartAccounts);
    }

    /**
     * D-COM-38: why a cart that has accounts to pay by still offers none —
     * its lines share no payment method — as the sentence the buyer reads,
     * naming the items and what each allows. Null when something is offered,
     * when no line lists anything, and when the brand would offer nothing to
     * any cart (ADR-0081 point 3's own sentence, and D-COM-35's, apply).
     *
     * @param  Collection<int, CartLine>|null  $liveLines
     * @param  SupportCollection<string, ProductVariant>|null  $variants
     * @param  SupportCollection<int, SettlementAccount>|null  $offer  `displayForCart()` when the caller holds it, so the usual cart asks nothing more
     */
    public function conflictForCart(Cart $cart, ?Collection $liveLines = null, ?SupportCollection $variants = null, ?SupportCollection $offer = null): ?string
    {
        $lines = $this->liveLinesOf($cart, $liveLines);

        if (! $this->anyListNarrows($lines)) {
            return null;
        }

        if (($offer ?? $this->displayForCart($cart, $lines, $variants))->isNotEmpty() || $this->offersInvoiceForCart($cart, $lines)) {
            return null;
        }

        $standing = $this->withExistingNarrowings($cart, $lines, $variants, $this->displayForBrand($cart->brand_id));

        return PaymentMethodConflict::messageFor($lines, array_values($standing
            ->flatMap(fn (SettlementAccount $account): array => $this->methodKeysOf($account))
            ->unique()
            ->all()));
    }

    /**
     * ADR-0091 point 4 (#619): whether this cart may be paid by invoice —
     * every live line lists `invoice`. A product line, a deposit and a type
     * without a list never do, so invoice settles registration lines only,
     * and an empty cart offers nothing. Invoice needs no account, so neither
     * the brand's accounts nor the other narrowings come into it.
     *
     * @param  Collection<int, CartLine>|null  $liveLines
     */
    public function offersInvoiceForCart(Cart $cart, ?Collection $liveLines = null): bool
    {
        return $this->allLinesListInvoice($this->liveLinesOf($cart, $liveLines));
    }

    /**
     * The same over an existing order, for its pay page: a pending cart order
     * every line of which lists `invoice` (the lists travel onto the order
     * lines, #616) and that holds no invoice yet. An order that has one is on
     * its route already — the invoice, or a bank transfer's placement
     * Rechnung, or the paid one of a reversed order — and a direct
     * registration order carries no lists: today's invoice types keep their
     * own path (ADR-0080 point 2).
     */
    public function offersInvoiceForOrder(Order $order): bool
    {
        if ($order->settles_type !== self::SETTLES_CART || $order->status !== OrderStatus::Pending) {
            return false;
        }

        if ($order->hasInvoice()) {
            return false;
        }

        return $this->allLinesListInvoice(OrderLine::withoutBrandScope()->where('order_id', $order->getKey())->get());
    }

    /**
     * @param  Collection<int, CartLine>|Collection<int, OrderLine>  $lines
     */
    private function allLinesListInvoice(Collection $lines): bool
    {
        return $lines->isNotEmpty() && $lines->every(
            static fn (CartLine|OrderLine $line): bool => in_array(PaymentMethodKeys::INVOICE, $line->allowedPaymentMethods() ?? [], true),
        );
    }

    /**
     * The narrowings that do not come from a line's list: no `on_site` for
     * products only, no late transfer for goods collected at an event.
     *
     * @param  Collection<int, CartLine>  $lines  the cart's live lines
     * @param  SupportCollection<string, ProductVariant>|null  $variants
     * @param  Collection<int, SettlementAccount>  $accounts
     * @return Collection<int, SettlementAccount>
     */
    private function withExistingNarrowings(Cart $cart, Collection $lines, ?SupportCollection $variants, Collection $accounts): Collection
    {
        return $this->withoutLateTransferForCart(
            $cart,
            $lines,
            $variants,
            $this->withoutOnSiteIf($this->cartIsProductsOnly($lines), $accounts),
        );
    }

    /**
     * ADR-0091 point 4: only the accounts every listing line allows. A line
     * without a list narrows nothing.
     *
     * @param  iterable<CartLine|OrderLine>  $lines
     * @param  Collection<int, SettlementAccount>  $accounts
     * @return Collection<int, SettlementAccount>
     */
    private function withoutDisallowedMethods(iterable $lines, Collection $accounts): Collection
    {
        return $accounts
            ->filter(fn (SettlementAccount $account): bool => $this->linesAllow($lines, $account))
            ->values();
    }

    /**
     * @param  iterable<CartLine|OrderLine>  $lines
     */
    private function linesAllow(iterable $lines, SettlementAccount|string $account): bool
    {
        $keys = $this->methodKeysOf($account);

        foreach ($lines as $line) {
            $allowed = $line->allowedPaymentMethods();

            if ($allowed !== null && array_intersect($keys, $allowed) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The keys of a type's list an account answers to: its provider. The
     * `null` provider, the local and testing stand-in for a hosted PSP
     * (`LocalHostedCheckoutAdapter`, ADR-0047 point 6), answers to every
     * hosted provider's key, so a demo brand without a real PSP can still be
     * paid by a type limited to card.
     *
     * @return list<string>
     */
    public function methodKeysOf(SettlementAccount|string $account): array
    {
        $provider = $account instanceof SettlementAccount ? $account->provider : $account;

        return $provider === SettlementAccount::PROVIDER_NULL
            ? [SettlementAccount::PROVIDER_STRIPE, SettlementAccount::PROVIDER_MOLLIE, SettlementAccount::PROVIDER_UNZER]
            : [$provider];
    }

    /**
     * @param  Collection<int, CartLine>  $lines
     */
    private function anyListNarrows(Collection $lines): bool
    {
        return $lines->contains(static fn (CartLine $line): bool => $line->allowedPaymentMethods() !== null);
    }

    /**
     * The cart's lines that are in it: the caller's when it holds them, else
     * read — the one read every narrowing of a cart shares.
     *
     * @param  Collection<int, CartLine>|null  $liveLines
     * @return Collection<int, CartLine>
     */
    private function liveLinesOf(Cart $cart, ?Collection $liveLines): Collection
    {
        return ($liveLines ?? CartLine::withoutBrandScope()->where('cart_id', $cart->getKey())->orderBy('position')->orderBy('id')->get())
            ->whereNull('removed_at')
            ->values();
    }

    /**
     * The lines of an order that carry a list; the rest narrow nothing.
     *
     * @return Collection<int, OrderLine>
     */
    private function listedLinesOf(Order $order): Collection
    {
        return OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->whereNotNull('payment_methods')
            ->get();
    }

    /**
     * D-COM-35: no bank transfer for goods collected at an event once it
     * could no longer be due by the day before. Asked only where a transfer
     * is on offer at all, so a cart page without one reads nothing more.
     *
     * @param  Collection<int, CartLine>|null  $liveLines
     * @param  SupportCollection<string, ProductVariant>|null  $variants
     * @param  Collection<int, SettlementAccount>  $accounts
     * @return Collection<int, SettlementAccount>
     */
    private function withoutLateTransferForCart(Cart $cart, ?Collection $liveLines, ?SupportCollection $variants, Collection $accounts): Collection
    {
        if (! $this->offersTransfer($accounts)) {
            return $accounts;
        }

        return $this->withoutTransferIf(
            ! $this->transferLimits->allowsTransfer((string) $cart->brand_id, $this->transferLimits->forCart($cart, $liveLines, $variants)),
            $accounts,
        );
    }

    /**
     * @param  SupportCollection<int, SettlementAccount>  $accounts
     */
    private function offersTransfer(SupportCollection $accounts): bool
    {
        return $accounts->contains(fn (SettlementAccount $account): bool => $account->provider === SettlementAccount::PROVIDER_BANK_TRANSFER);
    }

    /**
     * @param  Collection<int, SettlementAccount>  $accounts
     * @return Collection<int, SettlementAccount>
     */
    private function withoutTransferIf(bool $tooLate, Collection $accounts): Collection
    {
        return $accounts
            ->reject(fn (SettlementAccount $account): bool => $tooLate && $account->provider === SettlementAccount::PROVIDER_BANK_TRANSFER)
            ->values();
    }

    /**
     * Paying at the door makes no sense for goods only: those accounts drop
     * out of an offer that is products only.
     *
     * @param  Collection<int, SettlementAccount>  $accounts
     * @return Collection<int, SettlementAccount>
     */
    private function withoutOnSiteIf(bool $productsOnly, Collection $accounts): Collection
    {
        return $accounts
            ->reject(fn (SettlementAccount $account): bool => $productsOnly && $account->provider === SettlementAccount::PROVIDER_ON_SITE)
            ->values();
    }

    /**
     * Whether `$account` is one this cart's offer holds — every line's list
     * allows it and the existing narrowings leave it, the question
     * `PlaceOrderFromCart` re-asks at checkout.
     *
     * @param  Collection<int, CartLine>|null  $liveLines
     */
    public function fitsCart(SettlementAccount $account, Cart $cart, ?Collection $liveLines = null): bool
    {
        $lines = $this->liveLinesOf($cart, $liveLines);

        if (! $this->linesAllow($lines, $account)) {
            return false;
        }

        return match ($account->provider) {
            SettlementAccount::PROVIDER_ON_SITE => ! $this->cartIsProductsOnly($lines),
            SettlementAccount::PROVIDER_BANK_TRANSFER => $this->transferLimits->allowsTransfer((string) $cart->brand_id, $this->transferLimits->forCart($cart, $lines)),
            default => true,
        };
    }

    /**
     * @param  Collection<int, CartLine>  $liveLines  the cart's live lines
     */
    private function cartIsProductsOnly(Collection $liveLines): bool
    {
        return $liveLines->isNotEmpty() && $liveLines->every(static fn (CartLine $line): bool => $line->kind === CartLineKind::Product);
    }

    private function orderIsProductsOnly(Order $order): bool
    {
        if ($order->settles_type !== self::SETTLES_CART) {
            return false;
        }

        $lines = OrderLine::withoutBrandScope()->where('order_id', $order->getKey());

        return (clone $lines)->exists()
            // A deposit line (D-COM-26) is goods too: it follows its product line.
            && (clone $lines)->where(fn (Builder $query): Builder => $query
                ->whereNull('settles_kind')
                ->orWhereNotIn('settles_kind', [ProductTargetProvider::KIND_PRODUCT, OrderLine::KIND_DEPOSIT]))
                ->doesntExist();
    }
}

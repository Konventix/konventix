<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Targets\ProductTargetProvider;

/**
 * Every account a payer may choose (ADR-0046, ADR-0071 point 1): live,
 * offered, and backed by an adapter that either hosts a checkout or defers
 * settlement to a person. The one answer the pay pages, the cart and
 * `PlaceOrderFromCart` read — before ADR-0071 each asked
 * `instanceof ProvidesHostedCheckout` on its own.
 *
 * Two narrowings. `on_site` is not offered for a cart, or a cart order,
 * whose live lines are all shop products (spec §2.3) — there is nothing to
 * collect at an entrance for merchandise. `bank_transfer` is not offered for
 * goods collected at an event once a transfer could no longer be due by the
 * day before it (D-COM-35, `PickupTransferLimits`) — only the methods that
 * settle at once are. Removed lines (#219) do not count. Everything else is
 * the brand admin's switch.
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
        return $this->withoutLateTransferForCart(
            $cart,
            $liveLines,
            $variants,
            $this->withoutOnSiteIf($this->cartIsProductsOnly($cart, $liveLines), $this->displayForBrand($cart->brand_id)),
        );
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function forCart(Cart $cart): Collection
    {
        $productsOnly = $this->cartIsProductsOnly($cart);

        return $this->withoutLateTransferForCart($cart, null, null, $this->withoutOnSiteIf($productsOnly, $this->forBrand($cart->brand_id)));
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function forOrder(Order $order): Collection
    {
        $productsOnly = $this->orderIsProductsOnly($order);
        $accounts = $this->withoutOnSiteIf($productsOnly, $this->forBrand($order->brand_id));

        if (! $this->offersTransfer($accounts)) {
            return $accounts;
        }

        return $this->withoutTransferIf(
            ! $this->transferLimits->allowsTransfer((string) $order->brand_id, $this->transferLimits->forOrder($order)),
            $accounts,
        );
    }

    /**
     * Whether a cart's offer lacks a bank transfer the brand offers (D-COM-35:
     * the only rule that withholds one) — what the cart page tells the
     * buyer, from two lists it already holds.
     *
     * @param  SupportCollection<int, SettlementAccount>  $brandAccounts  `displayForBrand()`
     * @param  SupportCollection<int, SettlementAccount>  $cartAccounts  `displayForCart()`
     */
    public function withholdsTransfer(SupportCollection $brandAccounts, SupportCollection $cartAccounts): bool
    {
        return $this->offersTransfer($brandAccounts) && ! $this->offersTransfer($cartAccounts);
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
     * @param  Collection<int, CartLine>|null  $liveLines
     */
    public function fitsCart(SettlementAccount $account, Cart $cart, ?Collection $liveLines = null): bool
    {
        return match ($account->provider) {
            SettlementAccount::PROVIDER_ON_SITE => ! $this->cartIsProductsOnly($cart, $liveLines),
            SettlementAccount::PROVIDER_BANK_TRANSFER => $this->transferLimits->allowsTransfer((string) $cart->brand_id, $this->transferLimits->forCart($cart, $liveLines)),
            default => true,
        };
    }

    /**
     * @param  Collection<int, CartLine>|null  $liveLines
     */
    private function cartIsProductsOnly(Cart $cart, ?Collection $liveLines = null): bool
    {
        if ($liveLines !== null) {
            $live = $liveLines->whereNull('removed_at');

            return $live->isNotEmpty() && $live->every(static fn (CartLine $line): bool => $line->kind === CartLineKind::Product);
        }

        $live = CartLine::withoutBrandScope()->where('cart_id', $cart->getKey())->whereNull('removed_at');

        return (clone $live)->exists()
            && (clone $live)->where('kind', '!=', CartLineKind::Product->value)->doesntExist();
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

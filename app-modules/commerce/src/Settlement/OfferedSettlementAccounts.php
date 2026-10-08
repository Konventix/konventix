<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * Every account a payer may choose (ADR-0046, ADR-0071 point 1): live,
 * offered, and backed by an adapter that either hosts a checkout or defers
 * settlement to a person. The one answer the pay pages, the cart and
 * `PlaceOrderFromCart` read — before ADR-0071 each asked
 * `instanceof ProvidesHostedCheckout` on its own.
 *
 * One narrowing (spec §2.3): `on_site` is not offered for a cart, or a cart
 * order, whose live lines are all shop products — there is nothing to
 * collect at an entrance for merchandise. Removed lines (#219) do not
 * count. Everything else is the brand admin's switch.
 *
 * Stateless apart from the registry; safe as a plain container resolution
 * under Octane.
 */
final class OfferedSettlementAccounts
{
    private const string KIND_PRODUCT = 'product';

    private const string SETTLES_CART = 'cart';

    public function __construct(private readonly SettlementAdapterRegistry $registry) {}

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
     * ADR-0080 point 3: the cart's "Pay as instructed" option — offered
     * exactly when nothing else is, so a brand that connects any selectable
     * account (hosted, bank transfer, on-site) stops offering it at once.
     */
    public function offersManualCheckout(Cart $cart): bool
    {
        return $this->forCart($cart)->isEmpty();
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function forCart(Cart $cart): Collection
    {
        $productsOnly = $this->cartIsProductsOnly($cart);

        return $this->forBrand($cart->brand_id)
            ->reject(fn (SettlementAccount $account): bool => $productsOnly && $account->provider === SettlementAccount::PROVIDER_ON_SITE)
            ->values();
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function forOrder(Order $order): Collection
    {
        $productsOnly = $this->orderIsProductsOnly($order);

        return $this->forBrand($order->brand_id)
            ->reject(fn (SettlementAccount $account): bool => $productsOnly && $account->provider === SettlementAccount::PROVIDER_ON_SITE)
            ->values();
    }

    public function fitsCart(SettlementAccount $account, Cart $cart): bool
    {
        return $account->provider !== SettlementAccount::PROVIDER_ON_SITE || ! $this->cartIsProductsOnly($cart);
    }

    private function cartIsProductsOnly(Cart $cart): bool
    {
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
            && (clone $lines)->where(fn (Builder $query): Builder => $query
                ->whereNull('settles_kind')
                ->orWhere('settles_kind', '!=', self::KIND_PRODUCT))
                ->doesntExist();
    }
}

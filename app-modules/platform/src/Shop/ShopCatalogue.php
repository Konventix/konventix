<?php

declare(strict_types=1);

namespace Konventix\Platform\Shop;

/**
 * ADR-0080: whether a brand has anything in its shop. Platform owns the
 * contract, Commerce binds it (`BrandShopCatalogue`) — the same inversion as
 * `WaitingRoomGate` — so a module that only needs the answer (Identity's
 * welcome mail) never imports Commerce. Callers check `app()->bound()`
 * first: an instance without Commerce's binding answers "nothing to show".
 */
interface ShopCatalogue
{
    public function hasPublishedProducts(string $brandId): bool;
}

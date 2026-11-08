<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * The ticket types of an event a visitor can see and buy on its public page
 * (D-PUB-01, #757): Event's LAN Party Publishing document asks, and never
 * imports Registration to do so (ADR-0004). Platform owns the contract and
 * the default; Registration binds the one implementation, which answers with
 * exactly the offers the landing page shows (`Offers\PublicOffers`): public
 * types whose sale is not over, never a hidden, link-only, invite-only or
 * code-gated one.
 *
 * Whether the *event* may be shown at all is the caller's decision. The
 * default binding (`NoPublicTicketOffers`) answers an empty list, so an
 * instance without Registration lists no tickets: it fails closed.
 */
interface PublicTicketOffers
{
    /**
     * @return list<PublicTicketOffer>
     */
    public function forEvent(string $brandId, string $eventId): array;
}

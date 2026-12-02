<?php

declare(strict_types=1);

namespace Konventix\Registration\Offers;

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Sales\PublicTicketOffer;
use Konventix\Platform\Sales\PublicTicketOffers;
use Konventix\Platform\Sales\TicketAvailability;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\TicketStatsState;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Stats\PublicTicketStats;

/**
 * Registration's binding of Platform's `Sales\PublicTicketOffers` (D-PUB-01,
 * #757): the ticket types Event's LAN Party Publishing document may list.
 *
 * Which types is not decided here: it is `PublicOffers::query()`, the one
 * answer the landing page and the `tickets-for-event` block already share,
 * so a hidden, link-only or invite-only type, and one whose sale is over,
 * can never reach a directory. The price is what the page prints
 * (`PriceDeclarationData::display` picks the end price's gross or net amount,
 * and the declared net amount where no end price could be computed), the
 * availability the `ticket-stats` block's word for the same type
 * (`PublicTicketStats`): a full quota reads sold out, and so does a quota
 * only held in carts (nothing can be bought right now). "Few left" is a
 * per-block threshold of the organisation and has no counterpart in a
 * listing, so it reads as on sale.
 *
 * @phpstan-import-type Snapshot from PublicTicketStats
 */
final class RegistrationPublicTicketOffers implements PublicTicketOffers
{
    public function __construct(
        private readonly PublicTicketStats $stats,
        private readonly BrandContext $brands,
    ) {}

    public function forEvent(string $brandId, string $eventId): array
    {
        /** @var list<RegistrationType> $types */
        $types = array_values(PublicOffers::query()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->get()
            ->all());

        if ($types === []) {
            return [];
        }

        $endPrices = PublicOffers::endPricesFor($types);
        $snapshot = $this->stats->snapshot($brandId, $eventId);
        $brandCurrency = $this->brands->current()?->currency;
        $offers = [];

        foreach ($types as $index => $type) {
            $declaration = $type->price_declaration;
            $endPrice = $endPrices[$index] ?? null;

            $price = match (true) {
                $declaration === null => '0.00',
                $endPrice === null => $type->unitAmountNetAt($declaration->unitAmountNet),
                $declaration->display === PriceDisplay::Gross => $endPrice->unitAmountGross,
                default => $endPrice->unitAmountNet,
            };

            $offers[] = new PublicTicketOffer(
                name: $type->name,
                price: $price,
                currency: $endPrice->currency ?? $brandCurrency,
                availability: $this->availabilityOf($type, $snapshot),
                salesStart: $type->sales_start,
                salesEnd: $type->sales_end,
            );
        }

        return $offers;
    }

    /**
     * @param  Snapshot  $snapshot
     */
    private function availabilityOf(RegistrationType $type, array $snapshot): TicketAvailability
    {
        // A type that takes no place at the event is not in the snapshot and
        // has no ceiling: its state is its sales window alone.
        $row = $this->stats->rows($snapshot, [$type->id], perType: false, fewLeftThreshold: 0, withNumbers: false)[0] ?? null;

        return match ($row?->state) {
            TicketStatsState::BeforeSale => TicketAvailability::BeforeSale,
            TicketStatsState::SoldOut, TicketStatsState::InCarts => TicketAvailability::SoldOut,
            TicketStatsState::AfterSale => TicketAvailability::SaleOver,
            TicketStatsState::OnSale, TicketStatsState::FewLeft => TicketAvailability::OnSale,
            null => match (true) {
                $type->sales_start !== null && now()->lessThan($type->sales_start) => TicketAvailability::BeforeSale,
                default => TicketAvailability::OnSale,
            },
        };
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Registration\Offers;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Data\EndPriceData;
use Konventix\Platform\Pricing\EndPriceCalculator;
use Konventix\Registration\Data\PublicOfferData;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Models\RegistrationType;

/**
 * The one answer to "which of an event's types may a visitor be shown right
 * now" (bugfix round 2026-09-21, Task 7). The `event.landing` slot and the
 * `tickets-for-event` static-page block both render the same offers, and
 * two hand-copied queries would drift the day one of them learns a new
 * rule — the sales window (#218) already had to be added in two places.
 *
 * The rule: only `Public` types — `Link` and `InviteOnly` are reachable with
 * a token and must not be advertised to someone who does not hold one
 * (D-COM-02) — whose sale is not over (`RegistrationType::scopeSaleNotOver()`,
 * kept beside `isOnSale()`). A sale that has not started yet stays in the
 * list, announced rather than linked, so the page can carry the "sale
 * starts" date a visitor came for. Ordered by name.
 *
 * `RegistrationType::publicOfferStatus()` is the same rule as a per-row
 * answer (why a type is or is not here); `Offered` and `NotYetOnSale` are
 * exactly the types this query returns, pinned by `PublicOffersTest`.
 *
 * Whether the *event* may be shown at all is not decided here: the landing
 * page is addressed by the event and Event has already decided, while a
 * static page or `/shop` has no event in its address and asks
 * `EventSummary::scopeListedPublicly()` first.
 */
final class PublicOffers
{
    /**
     * @return Builder<RegistrationType>
     */
    public static function query(): Builder
    {
        return RegistrationType::query()
            ->where('visibility', RegistrationVisibility::Public)
            ->saleNotOver()
            ->orderBy('name');
    }

    /**
     * How long a cached rendering of these offers stays right: the seconds
     * to the next sale START or END, or door phase START, among them (an
     * announced type goes on sale, an offered one goes off, one in the
     * normal phase turns to the Abendkasse price), capped at `$maxSeconds`, never below 1.
     * The one sales-boundary TTL for every cached view of offers (0.24.2:
     * the shop slot, the landing page, the `tickets-for-event` block).
     *
     * @param  iterable<RegistrationType>  $types
     */
    public static function ttlFor(iterable $types, int $maxSeconds = 600): int
    {
        $now = now();
        $next = null;

        foreach ($types as $type) {
            // The door phase starts a new price and new payment methods, so
            // its start is a boundary like the sales window's (#823).
            foreach ([$type->sales_start, $type->sales_end, $type->door_starts_at] as $boundary) {
                if ($boundary !== null && $boundary->greaterThan($now) && ($next === null || $boundary->lessThan($next))) {
                    $next = $boundary;
                }
            }
        }

        if ($next === null) {
            return max(1, $maxSeconds);
        }

        return (int) max(1, min($maxSeconds, ceil($now->diffInSeconds($next))));
    }

    /**
     * One event's offers, as the landing page and the block show them.
     *
     * @return list<PublicOfferData>
     */
    public static function forEvent(string $eventId): array
    {
        return self::dataFor(self::typesFor($eventId));
    }

    /**
     * The landing page's offers as arrays, cached in the event's scope
     * (0.24.2): bumped by `InvalidateShopOffers` on a type's write, and held
     * no longer than the next sale start or end among them
     * ({@see self::ttlFor()}, at most 60 s) so "announced" and "on sale"
     * flip on time.
     *
     * @return list<array<string, mixed>>
     */
    public static function cachedForEvent(string $brandId, string $eventId): array
    {
        /** @var array{ttl: int, offers: list<array<string, mixed>>} $entry */
        $entry = app(BrandCache::class)->rememberIn(
            $brandId,
            'event:'.$eventId,
            'offers',
            static function () use ($eventId): array {
                $types = self::typesFor($eventId);

                // The lifetime travels inside the value: the TTL closure below
                // receives the computed entry, nothing is captured by reference.
                return [
                    'ttl' => self::ttlFor($types, 60),
                    'offers' => array_map(
                        static fn (PublicOfferData $offer): array => $offer->toArray(),
                        self::dataFor($types),
                    ),
                ];
            },
            static fn (array $entry): int => $entry['ttl'],
        );

        return $entry['offers'];
    }

    /**
     * {@see self::ttlFor()} over an event's current offered types.
     */
    public static function ttlForEvent(string $eventId, int $maxSeconds = 600): int
    {
        return self::ttlFor(self::typesFor($eventId), $maxSeconds);
    }

    /**
     * @return list<RegistrationType>
     */
    private static function typesFor(string $eventId): array
    {
        /** @var list<RegistrationType> */
        return array_values(self::query()->where('event_id', $eventId)->get()->all());
    }

    /**
     * @param  list<RegistrationType>  $types
     * @return list<PublicOfferData>
     */
    private static function dataFor(array $types): array
    {
        $prices = self::endPricesWithDoorFeeFor($types);

        return array_map(
            fn (RegistrationType $type, int $index): PublicOfferData => PublicOfferData::ofType(
                $type,
                endPrice: $prices['current'][$index],
                doorFeeEndPrice: $prices['doorFee'][$index],
            ),
            $types,
            array_keys($types),
        );
    }

    /**
     * What these offers actually cost, one entry per type and in the same
     * order — `null` for a free type and for anything that could not be
     * priced (#234, D-COM-20).
     *
     * ADR-0017 across a module boundary: this module declares a net amount
     * and a tax *class* and knows neither the rate nor the operator's §19
     * election; Commerce computes the end price behind Platform's
     * `Pricing\EndPriceCalculator`, and nothing here imports
     * `Commerce\Tax\*` (ADR-0004, pinned by `ArchitectureTest`).
     *
     * Resolved once for the whole list rather than per offer: a landing
     * page with a dozen types would otherwise ask the operator's settings a
     * dozen times for an answer that cannot differ between two offers of
     * one brand. Shared with the `shop.index` slot closure, which builds
     * its list from a different query.
     *
     * `app()->bound()` first, and the container read happens *here* rather
     * than in a constructor: this is called from a slot closure the
     * `SlotRegistry` singleton outlives the request with (ADR-0003,
     * `.ai/rules/providers.md`), and an injected calculator would be pinned
     * into an Octane worker along with the brand it first saw. Nothing
     * bound at all is the fail-soft case the contract describes — the
     * caller then renders net, which is what these pages did before #234.
     *
     * @param  list<RegistrationType>  $types
     * @return list<EndPriceData|null>
     */
    public static function endPricesFor(array $types): array
    {
        return self::endPricesWithDoorFeeFor($types)['current'];
    }

    /**
     * {@see self::endPricesFor()} and, beside it, what each type's door fee
     * costs on its own (#823): the same calculator pass, so the fee a page
     * names ("Ab 22:00 Abendkasse: +11,90 €") is in the display basis of the
     * price next to it, computed by Commerce and not by the browser.
     *
     * `current` is the price a fresh booking pays *now*: in the door phase the
     * base plus the fee, otherwise the base. `doorFee` is null for a type with
     * no door fee, and for one whose fee could not be priced.
     *
     * @param  list<RegistrationType>  $types
     * @return array{current: list<EndPriceData|null>, doorFee: list<EndPriceData|null>}
     */
    public static function endPricesWithDoorFeeFor(array $types): array
    {
        /** @var list<EndPriceData|null> $current */
        $current = array_fill(0, count($types), null);
        /** @var list<EndPriceData|null> $doorFee */
        $doorFee = array_fill(0, count($types), null);

        if ($types === [] || ! app()->bound(EndPriceCalculator::class)) {
            return ['current' => $current, 'doorFee' => $doorFee];
        }

        /** @var list<array{index: int, fee: bool}> $positions */
        $positions = [];
        /** @var list<array{unitAmountNet: string, taxClass: string}> $lines */
        $lines = [];

        foreach ($types as $index => $type) {
            $declaration = $type->price_declaration;

            // A free type has no price at all, never a zero one (ADR-0017)
            // — it stays null and the card says "Free".
            if ($declaration === null) {
                continue;
            }

            $positions[] = ['index' => $index, 'fee' => false];
            $lines[] = [
                'unitAmountNet' => $type->unitAmountNetAt($declaration->unitAmountNet),
                'taxClass' => $declaration->taxClass->value,
            ];

            $fee = $type->door_starts_at !== null ? $type->doorFeeNet() : null;

            if ($fee !== null) {
                $positions[] = ['index' => $index, 'fee' => true];
                $lines[] = ['unitAmountNet' => $fee, 'taxClass' => $declaration->taxClass->value];
            }
        }

        if ($lines === []) {
            return ['current' => $current, 'doorFee' => $doorFee];
        }

        // Every type in one list belongs to the brand the request resolved
        // (`BelongsToBrand`'s global scope), so the first one names it.
        $answers = app(EndPriceCalculator::class)->endPricesFor($types[0]->brand_id, $lines);

        foreach ($positions as $position => $slot) {
            if ($slot['fee']) {
                $doorFee[$slot['index']] = $answers[$position] ?? null;
            } else {
                $current[$slot['index']] = $answers[$position] ?? null;
            }
        }

        return ['current' => array_values($current), 'doorFee' => array_values($doorFee)];
    }
}

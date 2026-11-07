<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\EventHubLayout;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The live hub's stored composition (design §6) as the token API answers it:
 * the same cards the console's hub page saves, `hubReplacesHome` beside them.
 * An event never saved has no layout, which reads as no cards.
 */
final class EventHubLayoutApiData extends Data
{
    /** @param  list<HubLayoutEntryData>  $cards */
    public function __construct(
        #[DataCollectionOf(HubLayoutEntryData::class)]
        public readonly array $cards,
        public readonly bool $hubReplacesHome,
    ) {}

    public static function ofLayout(?EventHubLayout $layout): self
    {
        if ($layout === null) {
            return new self([], false);
        }

        return new self(
            array_map(
                static fn (array $card): HubLayoutEntryData => new HubLayoutEntryData((string) $card['key'], (bool) $card['visible']),
                $layout->cards,
            ),
            (bool) $layout->hub_replaces_home,
        );
    }
}

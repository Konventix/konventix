<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Carbon\CarbonInterface;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Event › Sponsors (event sponsors design §4): the event's chosen sponsors
 * in order, the brand's other sponsors, and whether the event has ended —
 * which decides the badge an inactive chosen sponsor wears ("hidden while
 * the event has not ended", D-SPO-04).
 */
#[TypeScript]
final class EventSponsorsPageData extends Data
{
    /**
     * @param  list<SponsorOptionData>  $selected
     * @param  list<SponsorOptionData>  $available
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly string $brandName,
        public readonly bool $hasEnded,
        #[DataCollectionOf(SponsorOptionData::class)]
        public readonly array $selected,
        #[DataCollectionOf(SponsorOptionData::class)]
        public readonly array $available,
    ) {}

    /**
     * @param  list<string>  $selectedIds  the event's selection, in order
     * @param  iterable<Sponsor>  $sponsors  every sponsor of the event's brand, by name
     */
    public static function of(
        EventSummary $summary,
        string $brandName,
        array $selectedIds,
        iterable $sponsors,
        CarbonInterface $now,
        MediaLibrary $library,
    ): self {
        $options = [];

        foreach ($sponsors as $sponsor) {
            $options[(string) $sponsor->getKey()] = SponsorOptionData::ofModel($sponsor, $library);
        }

        $selected = [];

        foreach ($selectedIds as $sponsorId) {
            if (isset($options[$sponsorId])) {
                $selected[] = $options[$sponsorId];
            }
        }

        return new self(
            eventId: $summary->event_id,
            eventName: $summary->name ?? $summary->event_id,
            brandName: $brandName,
            hasEnded: $summary->hasEndedAt($now),
            selected: $selected,
            available: array_values(array_diff_key($options, array_flip($selectedIds))),
        );
    }
}

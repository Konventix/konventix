<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Carbon\CarbonInterface;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Competition › Sponsors (competition sponsors and prizes design §4): the
 * competition's chosen sponsors in order, the brand's other sponsors,
 * whether the competition's event has ended (the inactive badge, D-SPO-04)
 * and whether it is cancelled (its page still shows the pick).
 */
#[TypeScript]
final class CompetitionSponsorsPageData extends Data
{
    /**
     * @param  list<SponsorOptionData>  $selected
     * @param  list<SponsorOptionData>  $available
     */
    public function __construct(
        public readonly string $competitionId,
        public readonly string $competitionName,
        public readonly ?string $eventName,
        public readonly string $brandName,
        public readonly bool $hasEnded,
        public readonly bool $cancelled,
        #[DataCollectionOf(SponsorOptionData::class)]
        public readonly array $selected,
        #[DataCollectionOf(SponsorOptionData::class)]
        public readonly array $available,
    ) {}

    /**
     * @param  list<string>  $selectedIds  the competition's selection, in order
     * @param  iterable<Sponsor>  $sponsors  every sponsor of the competition's brand, by name
     */
    public static function of(
        CompetitionSummary $summary,
        ?EventSummary $event,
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
            competitionId: $summary->competition_id,
            competitionName: $summary->name,
            eventName: $event?->name,
            brandName: $brandName,
            hasEnded: $event !== null && $event->hasEndedAt($now),
            cancelled: $summary->isCancelled(),
            selected: $selected,
            available: array_values(array_diff_key($options, array_flip($selectedIds))),
        );
    }
}

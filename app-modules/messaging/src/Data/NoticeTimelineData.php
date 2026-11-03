<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Notices\NoticeDelivery;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One notice's timeline (D-ESC-11, D-NTF-04) for `NoticeTimelineCard`: the
 * reached stages, the next one while pending, and the acknowledgement. A
 * module page that shows its subject's notices gets these from
 * `Notices\NoticeTimelines` and hands them to the card.
 */
#[TypeScript]
final class NoticeTimelineData extends Data
{
    /**
     * @param  list<NoticeStageRunData>  $stages
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $typeLabel,
        public readonly NoticeDelivery $delivery,
        public readonly string $raisedAt,
        #[DataCollectionOf(NoticeStageRunData::class)]
        public readonly array $stages,
        public readonly ?string $nextStageAt,
        public readonly NoticeStateData $state,
    ) {}
}

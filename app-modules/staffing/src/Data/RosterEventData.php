<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Konventix\Staffing\Models\EventSummary;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The event a roster belongs to, as Staffing's read model knows it.
 * `id` is the event's ULID (`event_id`), not the summary row's.
 */
#[TypeScript]
final class RosterEventData extends Data
{
    /**
     * @param  array<int, RosterDayData>  $days
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $name,
        public readonly ?string $slug,
        public readonly string $timezone,
        /** @var array<int, RosterDayData> */
        #[DataCollectionOf(RosterDayData::class)]
        public readonly array $days,
    ) {}

    public static function fromSummary(EventSummary $summary): self
    {
        return new self(
            id: $summary->event_id,
            name: $summary->name,
            slug: $summary->slug,
            timezone: $summary->eventTimezone(),
            days: array_map(
                static fn (array $day): RosterDayData => new RosterDayData($day['day_id'], $day['date'], $day['label']),
                $summary->programmeDays(),
            ),
        );
    }
}

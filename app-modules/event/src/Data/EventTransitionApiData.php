<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The answer of a lifecycle call (#750): the event as it is now, and the
 * warnings the console would have shown in its dialog. Empty for every
 * transition but a Start far ahead of the event.
 */
final class EventTransitionApiData extends Data
{
    /** @param  list<EventWarningData>  $warnings */
    public function __construct(
        public readonly EventApiData $event,
        #[DataCollectionOf(EventWarningData::class)]
        public readonly array $warnings,
    ) {}

    /** @param  list<EventWarningData>  $warnings */
    public static function of(Event $event, array $warnings = []): self
    {
        return new self(EventApiData::ofModel($event), $warnings);
    }
}

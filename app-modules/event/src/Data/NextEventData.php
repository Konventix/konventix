<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Carbon\CarbonImmutable;
use Konventix\Platform\Dashboard\TimelineEvent;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One brand's next event on the dashboard's event card (#525). `startsAt` and
 * `endsAt` are ISO 8601 with the offset of `timezone`, the BRAND's zone (the
 * zone its day runs in), not the event's own; `daysToStart` is the calendar
 * days to the start day in that zone (0 on the day itself) and null while
 * the event is running.
 */
#[TypeScript]
final class NextEventData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly bool $running,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly string $timezone,
        public readonly ?int $daysToStart,
        public readonly string $url,
    ) {}

    public static function of(TimelineEvent $event, string $brandName, string $timezone, CarbonImmutable $now): self
    {
        return new self(
            brandId: $event->brandId,
            brandName: $brandName,
            eventId: $event->id,
            eventName: $event->name,
            running: $event->running,
            startsAt: $event->startsAt->setTimezone($timezone)->toIso8601String(),
            endsAt: $event->endsAt->setTimezone($timezone)->toIso8601String(),
            timezone: $timezone,
            daysToStart: $event->running ? null : $event->daysToStart($now, $timezone),
            url: route('admin.events.show', $event->id, absolute: false),
        );
    }
}

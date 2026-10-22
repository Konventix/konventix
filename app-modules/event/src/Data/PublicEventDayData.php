<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\EventDay;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One programme day on the landing page. `date` is a calendar date
 * (`YYYY-MM-DD`), a day and not an instant: the page words it with
 * `formatCalendarDate()` and never moves it into anybody's zone.
 */
#[TypeScript]
final class PublicEventDayData extends Data
{
    public function __construct(
        public readonly string $date,
        public readonly int $sequence,
        public readonly ?string $label,
    ) {}

    public static function forDay(EventDay $day): self
    {
        return new self(
            date: $day->date->toDateString(),
            sequence: $day->sequence,
            label: $day->label,
        );
    }
}

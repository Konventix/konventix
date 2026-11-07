<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\EventDay;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One programme day in the event form. `day_ends_at` is the wire key, posted
 * back verbatim: `HH:MM` when the day ends after midnight (D-HUB-01), null for
 * 00:00 of the next day, so the property keeps the wire name.
 */
#[TypeScript]
final class EventDayFormData extends Data
{
    public function __construct(
        /** A calendar date, `YYYY-MM-DD`. */
        public readonly string $date,
        public readonly ?string $label,
        public readonly ?string $day_ends_at,
    ) {}

    /**
     * @param  iterable<EventDay>  $days
     * @return list<self>
     */
    public static function ofDays(iterable $days): array
    {
        $rows = [];

        foreach ($days as $day) {
            $rows[] = new self($day->date->toDateString(), $day->label, $day->day_ends_at);
        }

        return $rows;
    }
}

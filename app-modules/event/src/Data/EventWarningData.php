<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Data;

/**
 * Something a lifecycle call went through with anyway but a client should
 * show (D-EVL-03: starting an event that is more than a day away). `code` is
 * for programs, `message` for people; `days` is the whole calendar days
 * until the event's first day, on its own clock.
 */
final class EventWarningData extends Data
{
    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly ?int $days,
    ) {}
}

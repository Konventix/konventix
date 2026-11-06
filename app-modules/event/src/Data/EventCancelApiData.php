<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The body of Cancel (D-EVL-02, D-V1-18): the event's name, as for Conclude
 * and Archive, and the reason code the console's dialog asks for and
 * `CancelEvent` stores (`required`, at most 64 characters, free text there too).
 */
final class EventCancelApiData extends Data
{
    public function __construct(
        #[Required, StringType, Max(255)]
        public readonly string $name,
        #[Required, StringType, Max(64)]
        public readonly string $reasonCode,
    ) {}
}

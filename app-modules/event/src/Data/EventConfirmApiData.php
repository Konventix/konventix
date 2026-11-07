<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The body of Conclude and Archive (D-EVL-02, D-V1-18): the event's name, which
 * the server compares as the console's dialog does. A token cannot click
 * through a dialog, so the name stands in for the person typing it.
 */
final class EventConfirmApiData extends Data
{
    public function __construct(
        #[Required, StringType, Max(255)]
        public readonly string $name,
    ) {}
}

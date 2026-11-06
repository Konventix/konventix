<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/**
 * What closing the reports on a target did (#741): how many were closed and
 * the labels of the fields a reset left alone because the person is out of the
 * caller's reach.
 */
final class PlatformModerationResolutionData extends Data
{
    /** @param  list<string>  $skippedFields */
    public function __construct(
        public readonly int $closed,
        public readonly array $skippedFields,
    ) {}
}

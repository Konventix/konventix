<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/** A comment after a moderation decision (#741): its id and the state it is in now. */
final class PlatformModerationDecisionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $state,
    ) {}
}

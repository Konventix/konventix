<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A like was given or taken back on a subject. `count` is the recounted
 * total. Dispatched after commit.
 */
final class ReactionChanged
{
    use Dispatchable;

    public function __construct(
        public readonly string $brandId,
        public readonly string $module,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly bool $reacted,
        public readonly int $count,
    ) {}
}

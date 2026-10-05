<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

/**
 * The handler's answer to a liveness probe. `known = false` means the
 * handler no longer has the match (TMT2 answered 404).
 */
final readonly class HandlerState
{
    public function __construct(
        public bool $known,
        public ?string $state,
    ) {}
}

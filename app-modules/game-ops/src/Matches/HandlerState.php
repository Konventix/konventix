<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

/**
 * The handler's answer to a liveness probe. `known = false` means the
 * handler no longer has the match (TMT2 answered 404). `finished` means the
 * handler still has it but it is over — TMT2 says `FINISHED` or stopped — so
 * it is no sign of life: a session still `live` after that lost its
 * MATCH_END or MATCH_STOP webhook, and the unhealthy threshold has to catch
 * it (final review M3).
 */
final readonly class HandlerState
{
    public function __construct(
        public bool $known,
        public ?string $state,
        public bool $finished = false,
    ) {}

    /** Whether the probe counts as the handler running the match. */
    public function isSignOfLife(): bool
    {
        return $this->known && ! $this->finished;
    }
}

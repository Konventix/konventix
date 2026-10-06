<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Carbon\CarbonImmutable;

/**
 * A provider's lease as last seen. `endpoint`, `allocatedAt` and `expiresAt`
 * are present from `Ready` on. Never carries credentials.
 */
final readonly class Lease
{
    /**
     * @param  array<string, string>  $labels
     */
    public function __construct(
        public string $id,
        public LeasePhase $phase,
        public array $labels,
        public int $ttlSeconds,
        public ?ServerEndpoint $endpoint,
        public ?CarbonImmutable $allocatedAt,
        public ?CarbonImmutable $expiresAt,
        public ?string $message,
    ) {}
}

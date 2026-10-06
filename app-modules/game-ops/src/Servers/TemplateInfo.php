<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

/**
 * A provider's server template as the console shows it (spec §11) and the
 * TTL clamp reads it (spec §6.2).
 */
final readonly class TemplateInfo
{
    public function __construct(
        public string $name,
        public string $game,
        public string $buildPolicy,
        public ?string $activeBuild,
        public int $readyServers,
        public int $defaultTtlSeconds,
        public int $maxTtlSeconds,
    ) {}
}

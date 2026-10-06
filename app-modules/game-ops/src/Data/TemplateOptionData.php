<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Servers\TemplateInfo;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One Spawnpoint template as the console shows it: the name a mode stores,
 * how many servers are ready now, the active build and policy, and the TTL
 * bounds a mode's TTL must respect.
 */
#[TypeScript]
final class TemplateOptionData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly int $readyServers,
        public readonly ?string $activeBuild,
        public readonly string $buildPolicy,
        public readonly int $defaultTtlSeconds,
        public readonly int $maxTtlSeconds,
    ) {}

    public static function ofInfo(TemplateInfo $info): self
    {
        return new self($info->name, $info->readyServers, $info->activeBuild, $info->buildPolicy, $info->defaultTtlSeconds, $info->maxTtlSeconds);
    }
}

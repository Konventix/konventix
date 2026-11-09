<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Carbon\CarbonImmutable;
use Konventix\GameOps\Status\ProbeResult;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The current status of one probed server (#760 slice 2, D-GOP-20), as the
 * lists read it from the cache. `name` is the CS2 server name or the
 * Minecraft MOTD as plain text. There is no player list, on purpose
 * (D-GOP-24): only counts are kept.
 */
#[TypeScript]
final class ServerStatusData extends Data
{
    public function __construct(
        public readonly bool $online,
        public readonly ?int $players,
        public readonly ?int $maxPlayers,
        public readonly ?string $map,
        public readonly ?string $version,
        public readonly ?string $name,
        public readonly ?int $latencyMs,
        public readonly string $checkedAt,
    ) {}

    public static function ofResult(ProbeResult $result, CarbonImmutable $at): self
    {
        return new self(
            online: $result->online,
            players: $result->players,
            maxPlayers: $result->maxPlayers,
            map: $result->map,
            version: $result->version,
            name: $result->name,
            latencyMs: $result->latencyMs,
            checkedAt: $at->toIso8601String(),
        );
    }
}

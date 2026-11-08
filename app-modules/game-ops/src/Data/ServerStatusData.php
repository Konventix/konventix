<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the last probe of a server found (D-GOP-20, #760): the shape the
 * console list and the players' server page carry in their `status` field.
 * Defined by the status slice (`gop-status`); the data-model slice ships the
 * contract's fields so the rows can type the field, and passes null until
 * the probe fills it. Never carries a player name (D-GOP-24).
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
        public readonly ?int $latencyMs,
        public readonly string $checkedAt,
    ) {}
}

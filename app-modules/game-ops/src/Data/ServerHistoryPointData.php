<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One point of a server's player curve: the busiest minute of the bucket
 * (`players`, `maxPlayers`) and whether any sample of the bucket saw the
 * server answer. Buckets keep the chart to a few hundred points however long
 * the range is.
 */
#[TypeScript]
final class ServerHistoryPointData extends Data
{
    public function __construct(
        public readonly string $at,
        public readonly bool $online,
        public readonly ?int $players,
        public readonly ?int $maxPlayers,
        public readonly ?int $latencyMs,
    ) {}
}

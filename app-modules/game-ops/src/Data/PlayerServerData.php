<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\ServerKind;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A catalogue server as a ticket holder sees it on the event's server page
 * (#760): name, kind, the last probe's answer (null until one exists) and
 * the join data, and the client version when a specific one is needed (null
 * is latest, which players are told nothing about, D-GOP-26). No notes, no RCON, nothing an operator keeps.
 */
#[TypeScript]
final class PlayerServerData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ServerKind $kind,
        public readonly ServerJoinData $join,
        public readonly ?ServerStatusData $status = null,
        public readonly ?string $clientVersion = null,
    ) {}
}

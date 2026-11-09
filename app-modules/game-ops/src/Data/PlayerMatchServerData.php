<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A running match's server on the event's server page (#760, D-GOP-19): the
 * match's name and the spectator (TV) link, for ticket holders. The play
 * link with the password goes only to the match's players, elsewhere.
 * `clientVersion` is the match's game's specific version, null for latest
 * (D-GOP-26).
 */
#[TypeScript]
final class PlayerMatchServerData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $tvUrl,
        public readonly string $address,
        public readonly ?ServerStatusData $status = null,
        public readonly ?string $clientVersion = null,
    ) {}
}

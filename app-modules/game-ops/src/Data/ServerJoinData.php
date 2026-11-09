<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How to join one server (#760, D-GOP-19), built by `Servers\JoinLinks`.
 * Exists only for a viewer who holds a live ticket for the server's event
 * (or, for a match, plays in it): it can carry the join password, so it is
 * never built for anybody else. `connectUrl` is the CS2 Steam link, null
 * for Minecraft, which has only the `address` to copy.
 */
#[TypeScript]
final class ServerJoinData extends Data
{
    public function __construct(
        public readonly string $address,
        public readonly ?string $connectUrl,
        public readonly ?string $tvUrl,
        public readonly ?string $password,
    ) {}
}

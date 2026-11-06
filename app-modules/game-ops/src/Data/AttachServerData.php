<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;

/**
 * The body of `POST sessions/{session}:manual-server` (#751), documentation
 * and shape only: either `staticServerId` (a catalogue server, whose address
 * and passwords are copied server-side), or `host`, `port` and `rconPassword`
 * (with an optional `serverPassword`). The controller validates the one the
 * request names through the console's own `StaticServerPick` or
 * `ManualServerInput`. Both passwords are write-only.
 */
final class AttachServerData extends Data
{
    public function __construct(
        #[Nullable, Ulid]
        public readonly ?string $staticServerId = null,
        #[Nullable, Max(253)]
        public readonly ?string $host = null,
        #[Nullable, IntegerType, Between(1, 65535)]
        public readonly ?int $port = null,
        #[Nullable, Max(255)]
        public readonly ?string $rconPassword = null,
        #[Nullable, Max(255)]
        public readonly ?string $serverPassword = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A hand-run server the desk attaches to a session (spec §6.3, D-GOP-05):
 * the desk's fallback when Spawnpoint cannot deliver or is not reachable
 * (staging). The passwords go into the deployment's encrypted
 * `manual_secrets` and nowhere else; they are never sent back to a page.
 */
#[TypeScript]
final class ManualServerInput extends Data
{
    public function __construct(
        #[Required, Max(253), Regex('/^[A-Za-z0-9][A-Za-z0-9.-]*$/')]
        public readonly string $host,
        #[Required, IntegerType, Between(1, 65535)]
        public readonly int $port,
        #[Required, Max(255)]
        public readonly string $rconPassword,
        #[Nullable, Max(255)]
        public readonly ?string $serverPassword = null,
    ) {}
}

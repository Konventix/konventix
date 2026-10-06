<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The catalogue-server form (spec B12), create and edit alike. Host rules
 * are the manual server's (`ManualServerInput`). The secrets are write-only:
 * a blank one keeps the stored value (`SaveStaticServer`, the connections'
 * rule), `clearRconPassword` / `clearServerPassword` drop one on purpose.
 * That `gameId` is a game of this brand and that the name is free is the
 * Action's check, because both need the database.
 */
#[TypeScript]
final class StaticServerInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(80)]
        public readonly string $name,
        #[Required, Max(253), Regex('/^[A-Za-z0-9][A-Za-z0-9.-]*$/')]
        public readonly string $host,
        #[Required, IntegerType, Between(1, 65535)]
        public readonly int $port,
        #[Nullable, Ulid]
        public readonly ?string $gameId = null,
        #[Nullable, IntegerType, Between(1, 65535)]
        public readonly ?int $tvPort = null,
        #[Nullable, Max(255)]
        public readonly ?string $rconPassword = null,
        #[Nullable, Max(255)]
        public readonly ?string $serverPassword = null,
        #[BooleanType]
        public readonly bool $clearRconPassword = false,
        #[BooleanType]
        public readonly bool $clearServerPassword = false,
        #[Nullable, StringType, Max(500)]
        public readonly ?string $notes = null,
    ) {}
}

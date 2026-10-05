<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the desk's picker posts (spec B12): the catalogue server's id and
 * nothing else. Address and passwords are copied server-side by
 * `AttachManualServer`, so the browser never holds them.
 */
#[TypeScript]
final class StaticServerPick extends Data
{
    public function __construct(
        #[Required, Ulid]
        public readonly string $staticServerId,
    ) {}
}

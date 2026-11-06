<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** An event the board's picker offers: its id and name, nothing else (the brand stays server-side). */
#[TypeScript]
final class BoardEventOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}
}

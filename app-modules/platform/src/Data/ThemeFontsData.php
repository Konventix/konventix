<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The fonts a theme names, by family (D-THM-03; family rather than file id
 * so a theme file travels between instances and a family may have several
 * files). Null means the built-in default.
 */
#[TypeScript]
final class ThemeFontsData extends Data
{
    public function __construct(
        public ?string $heading = null,
        public ?string $body = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\Theme;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A theme by name, for headers and pickers. `kind` is its scope.
 */
#[TypeScript]
final class ThemeSummaryData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $kind,
    ) {}

    public static function ofTheme(Theme $theme): self
    {
        return new self((string) $theme->getKey(), $theme->name, $theme->scope);
    }
}

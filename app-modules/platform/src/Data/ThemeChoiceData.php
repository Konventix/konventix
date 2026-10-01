<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A member's stored theme choice for one brand, with the generation it was
 * made in (D-THM-07): a reset increments the brand's generation, and a
 * choice from an older one no longer counts.
 */
#[TypeScript]
final class ThemeChoiceData extends Data
{
    public function __construct(
        public string $themeId,
        public int $generation,
    ) {}
}

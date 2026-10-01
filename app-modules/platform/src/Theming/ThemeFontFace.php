<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

/**
 * One uploaded font file as the compiler needs it: the family it belongs
 * to, the root-relative URL the application serves it from, and the
 * weights and styles it covers (D-THM-03). Scalars only, so
 * `ThemeStylesheet::compile()` stays a pure function.
 */
final readonly class ThemeFontFace
{
    /**
     * @param  list<int>  $weights
     * @param  list<string>  $styles
     */
    public function __construct(
        public string $family,
        public string $url,
        public array $weights,
        public array $styles,
    ) {}
}

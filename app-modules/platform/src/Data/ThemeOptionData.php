<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\Theme;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One theme a brand page may wear (D-THM-08): its stylesheet URL and the
 * swatch the settings page draws for it. `kind` is the theme's scope —
 * `brand` for the brand's own theme, `catalogue` for an offered one.
 */
#[TypeScript]
final class ThemeOptionData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $kind,
        public ?string $url,
        public ThemePreviewData $preview,
    ) {}

    /**
     * @param  array<string, string>  $headingFontUrls
     */
    public static function ofTheme(Theme $theme, array $headingFontUrls): self
    {
        return new self(
            id: (string) $theme->getKey(),
            name: $theme->name,
            kind: $theme->scope,
            url: $theme->stylesheetUrl(),
            preview: ThemePreviewData::ofDocument($theme->document, $headingFontUrls),
        );
    }
}

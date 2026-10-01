<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Theming\TokenCatalog;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the settings page needs to draw a swatch of a theme without loading
 * its stylesheet (spec §5: colours, corners, shadow, font sample): the
 * light scheme's effective colours, the controls' radius, the surfaces'
 * shadow kind and the heading font with one of its files.
 */
#[TypeScript]
final class ThemePreviewData extends Data
{
    public function __construct(
        public string $accent,
        public string $onAccent,
        public string $surface,
        public string $text,
        public string $border,
        public int $radius,
        public string $shadow,
        public ?string $headingFamily,
        public ?string $headingFontUrl,
    ) {}

    /**
     * @param  array<string, string>  $headingFontUrls  family => one file URL of it
     */
    public static function ofDocument(ThemeDocumentData $document, array $headingFontUrls): self
    {
        $tokens = array_merge(TokenCatalog::lightDefaults(), $document->tokens);
        $heading = $document->fonts->heading;

        return new self(
            accent: $tokens['accent'],
            onAccent: $tokens['on-accent'],
            surface: $tokens['surface'],
            text: $tokens['text'],
            border: $tokens['border'],
            radius: $document->shape->controls->radius,
            shadow: $document->shape->surfaces->shadow,
            headingFamily: $heading,
            headingFontUrl: $heading === null ? null : ($headingFontUrls[$heading] ?? null),
        );
    }
}

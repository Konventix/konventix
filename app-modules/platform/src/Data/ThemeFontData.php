<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Theming\ThemeUsage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One font of the operator's list as the console shows it, and as the theme
 * editor loads it for its preview (`url` is the application's own,
 * root-relative file URL).
 */
#[TypeScript]
final class ThemeFontData extends Data
{
    /**
     * @param  array<int, int>  $weights
     * @param  array<int, string>  $styles
     */
    public function __construct(
        public string $id,
        public string $displayName,
        public string $family,
        public array $weights,
        public array $styles,
        public string $url,
        public int $sizeBytes,
        public bool $inUse,
    ) {}

    /**
     * @param  iterable<ThemeFont>  $fonts
     * @param  list<string>  $familiesInUse
     * @return list<self>
     */
    public static function ofModels(iterable $fonts, array $familiesInUse): array
    {
        $rows = [];

        foreach ($fonts as $font) {
            $rows[] = new self(
                id: (string) $font->getKey(),
                displayName: $font->display_name,
                family: $font->family,
                weights: array_map(intval(...), $font->weights),
                styles: array_map(strval(...), $font->styles),
                url: $font->fileUrl(),
                sizeBytes: $font->size_bytes,
                inUse: in_array($font->family, $familiesInUse, true),
            );
        }

        return $rows;
    }

    /**
     * The whole list, ordered for the console and the theme editor.
     *
     * @return list<self>
     */
    public static function library(ThemeUsage $usage): array
    {
        return self::ofModels(ThemeFont::query()->orderBy('family')->orderBy('display_name')->get(), $usage->familiesInUse());
    }
}

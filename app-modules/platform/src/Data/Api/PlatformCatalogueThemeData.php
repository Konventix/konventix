<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeUsage;
use Spatie\LaravelData\Data;

/**
 * A catalogue theme as the token API answers a write (#741): its name and
 * document, and how many brands offer it or default to it.
 */
final class PlatformCatalogueThemeData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ThemeDocumentData $document,
        public readonly int $offeredBy,
        public readonly int $defaultFor,
    ) {}

    public static function ofTheme(Theme $theme, ThemeUsage $usage): self
    {
        $id = (string) $theme->getKey();

        return new self($id, $theme->name, $theme->document, $usage->brandsOffering($id), $usage->brandsDefaultingTo($id));
    }
}

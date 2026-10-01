<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeUsage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the catalogue list.
 */
#[TypeScript]
final class CatalogueThemeRowData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public int $offeredBy,
        public int $defaultFor,
    ) {}

    /**
     * @param  iterable<Theme>  $themes
     * @return list<self>
     */
    public static function ofThemes(iterable $themes, ThemeUsage $usage): array
    {
        $rows = [];

        foreach ($themes as $theme) {
            $id = (string) $theme->getKey();
            $rows[] = new self($id, $theme->name, $usage->brandsOffering($id), $usage->brandsDefaultingTo($id));
        }

        return $rows;
    }
}

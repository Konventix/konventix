<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\UserThemeChoice;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the brand theme settings dialog shows (D-THM-06): the current
 * default and offered themes, the catalogue to offer from (compiled themes
 * only), and how many stored member choices a reset would remove. Choices
 * are read with `withoutBrandScope()` because the console runs on the admin
 * host, where BrandScope reads nothing (ADR-0029), and then narrowed
 * explicitly with `forBrand()` to the brand being edited — the explicit
 * filter is what makes the count this brand's, not the console scope.
 */
#[TypeScript]
final class BrandThemeSettingsViewData extends Data
{
    /**
     * @param  array<int, string>  $offeredThemeIds
     * @param  array<int, ThemeSummaryData>  $catalogue
     */
    public function __construct(
        public ?string $brandThemeId,
        public ?string $defaultThemeId,
        public array $offeredThemeIds,
        public int $generation,
        public int $choiceCount,
        #[DataCollectionOf(ThemeSummaryData::class)]
        public array $catalogue,
    ) {}

    public static function ofBrand(Brand $brand): self
    {
        $brandTheme = Theme::query()->brandThemeOf((string) $brand->getKey())->first();

        return new self(
            brandThemeId: $brandTheme === null ? null : (string) $brandTheme->getKey(),
            defaultThemeId: $brand->default_theme_id,
            offeredThemeIds: $brand->offeredThemeIds(),
            generation: (int) $brand->theme_generation,
            choiceCount: UserThemeChoice::withoutBrandScope()->forBrand((string) $brand->getKey())->count(),
            catalogue: array_values(Theme::query()
                ->catalogue()
                ->whereNotNull('css_hash')
                ->orderBy('name')
                ->get()
                ->map(static fn (Theme $theme): ThemeSummaryData => ThemeSummaryData::ofTheme($theme))
                ->all()),
        );
    }
}

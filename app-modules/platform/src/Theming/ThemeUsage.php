<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Illuminate\Support\Collection;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;

/**
 * Who uses what (ADR-0074): the themes that name a font family. A theme
 * document is JSON and the list is short (one theme per brand plus the
 * catalogue), so this reads the documents rather than keeping a reverse
 * index that could drift.
 */
final class ThemeUsage
{
    /**
     * @return Collection<int, Theme>
     */
    public function themesUsingFamily(string $family): Collection
    {
        return Theme::query()
            ->orderBy('id')
            ->get()
            ->filter(static fn (Theme $theme): bool => in_array($family, [$theme->document->fonts->heading, $theme->document->fonts->body], true))
            ->values();
    }

    public function isFamilyInUse(string $family): bool
    {
        return $this->themesUsingFamily($family)->isNotEmpty();
    }

    /**
     * @return list<string>
     */
    public function familiesInUse(): array
    {
        return array_values(array_unique(Theme::query()
            ->get()
            ->flatMap(static fn (Theme $theme): array => array_filter([$theme->document->fonts->heading, $theme->document->fonts->body]))
            ->all()));
    }

    public function brandsOffering(string $themeId): int
    {
        return Brand::query()->whereJsonContains('offered_theme_ids', $themeId)->count();
    }

    public function brandsDefaultingTo(string $themeId): int
    {
        return Brand::query()->where('default_theme_id', $themeId)->count();
    }

    /**
     * Brands that offer the theme or wear it by default, each counted once.
     */
    public function brandsReferencing(string $themeId): int
    {
        return Brand::query()
            ->where(fn ($query) => $query
                ->where('default_theme_id', $themeId)
                ->orWhereJsonContains('offered_theme_ids', $themeId))
            ->count();
    }
}

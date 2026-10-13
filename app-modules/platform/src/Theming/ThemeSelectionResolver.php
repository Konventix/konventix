<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Data\ThemeChoiceData;
use Konventix\Platform\Data\ThemeOptionData;
use Konventix\Platform\Data\ThemeSelectionData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Models\UserThemeChoice;

/**
 * What a brand page needs to pick its stylesheet (ADR-0074, D-THM-08).
 *
 * Selectable are the brand theme and the catalogue themes the brand offers
 * — brand theme first, then the brand's order (plan "Resolved" 13) — and
 * only those whose file exists, because an option without a file cannot be
 * worn. The default is the brand's stored default when it is selectable,
 * the brand theme otherwise. A brand without any file — not yet reached by
 * `themes:backfill` — gets no selection and renders the platform look.
 *
 * The brand's option list and default are cached per brand in `BrandCache`
 * (0.24.0 §4a) as plain arrays; the signed-in member's choice is cached per
 * user for five minutes and forgotten by `ChooseTheme`; a brand reset bumps the
 * brand.
 *
 * Bound scoped (PlatformServiceProvider) because it holds the scoped
 * BrandContext; it memoises nothing in-process — HandleInertiaRequests asks once per
 * request, and a memo would outlive the request inside a test's shared
 * container (.ai/rules/tests.md).
 */
final class ThemeSelectionResolver
{
    private const int CHOICE_TTL_SECONDS = 300;

    public static function choiceKey(string $userId): string
    {
        return "theme-choice:{$userId}";
    }

    public function __construct(
        private readonly BrandContext $brands,
        private readonly BrandCache $cache,
    ) {}

    public function forRequest(?string $userId): ?ThemeSelectionData
    {
        $brand = $this->brands->current();

        return $brand === null ? null : $this->forBrand($brand, $userId);
    }

    /**
     * `$userId` names the signed-in member whose stored choice rides along —
     * as stored: whether it is still offered and of the current generation is
     * the browser's decision (D-THM-08, `themePicker.js`).
     */
    public function forBrand(Brand $brand, ?string $userId): ?ThemeSelectionData
    {
        /** @var array{defaultThemeId: string|null, options: array<int, array<string, mixed>>} $cached */
        $cached = $this->cache->remember($brand->getKey(), 'theme-options', fn (): array => $this->options($brand));

        if ($cached['options'] === []) {
            return null;
        }

        return new ThemeSelectionData(
            brandId: (string) $brand->getKey(),
            defaultThemeId: $cached['defaultThemeId'],
            generation: (int) $brand->theme_generation,
            options: array_map(static fn (array $option): ThemeOptionData => ThemeOptionData::from($option), $cached['options']),
            choice: $userId === null ? null : $this->choiceOf($brand, $userId),
        );
    }

    /**
     * The brand's options and default as plain arrays — what `forBrand()`
     * caches per brand (0.24.0 §4a). A brand, theme or font write bumps it
     * (`InvalidateBrandCache`); the member's own choice stays outside.
     *
     * @return array{defaultThemeId: string|null, options: array<int, array<string, mixed>>}
     */
    private function options(Brand $brand): array
    {
        $themes = $this->selectableThemes($brand);

        if ($themes->isEmpty()) {
            return ['defaultThemeId' => null, 'options' => []];
        }

        $headingFontUrls = $this->headingFontUrls($themes);

        return [
            'defaultThemeId' => $this->defaultThemeId($brand, $themes),
            'options' => $themes
                ->map(static fn (Theme $theme): array => ThemeOptionData::ofTheme($theme, $headingFontUrls)->toArray())
                ->values()
                ->all(),
        ];
    }

    /**
     * @return Collection<int, Theme>
     */
    public function selectableThemes(Brand $brand): Collection
    {
        $offered = $brand->offeredThemeIds();

        $rows = Theme::query()
            ->withoutStylesheet()
            ->whereNotNull('css_hash')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $own) => $own->brandThemeOf((string) $brand->getKey()))
                ->orWhere(fn (Builder $catalogue) => $catalogue->catalogue()->whereIn('id', $offered)))
            ->get()
            ->keyBy(static fn (Theme $theme): string => (string) $theme->getKey());

        /** @var Collection<int, Theme> $ordered */
        $ordered = new Collection;
        $own = $rows->first(static fn (Theme $theme): bool => ! $theme->isCatalogue());

        if ($own instanceof Theme) {
            $ordered->push($own);
        }

        foreach ($offered as $themeId) {
            $theme = $rows->get($themeId);

            if ($theme instanceof Theme && $theme->isCatalogue()) {
                $ordered->push($theme);
            }
        }

        return $ordered;
    }

    /**
     * @param  Collection<int, Theme>  $themes
     */
    private function defaultThemeId(Brand $brand, Collection $themes): ?string
    {
        $ids = $themes->map(static fn (Theme $theme): string => (string) $theme->getKey())->all();

        if ($brand->default_theme_id !== null && in_array($brand->default_theme_id, $ids, true)) {
            return $brand->default_theme_id;
        }

        $own = $themes->first(static fn (Theme $theme): bool => ! $theme->isCatalogue());

        return $own instanceof Theme ? (string) $own->getKey() : null;
    }

    /**
     * One file URL per heading family the options name, for the swatch's
     * font sample — one query for all of them.
     *
     * @param  Collection<int, Theme>  $themes
     * @return array<string, string>
     */
    private function headingFontUrls(Collection $themes): array
    {
        $families = $themes
            ->map(static fn (Theme $theme): ?string => $theme->document->fonts->heading)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($families === []) {
            return [];
        }

        $urls = [];

        foreach (ThemeFont::query()->whereIn('family', $families)->orderBy('family')->orderBy('id')->get() as $font) {
            $urls[$font->family] ??= $font->fileUrl();
        }

        return $urls;
    }

    private function choiceOf(Brand $brand, string $userId): ?ThemeChoiceData
    {
        /** @var array{themeId: string|null, generation: int|null} $cached */
        $cached = $this->cache->remember($brand->getKey(), self::choiceKey($userId), function () use ($brand, $userId): array {
            $choice = UserThemeChoice::withoutBrandScope()
                ->forBrand((string) $brand->getKey())
                ->where('user_id', $userId)
                ->first();

            return [
                'themeId' => $choice === null ? null : (string) $choice->theme_id,
                'generation' => $choice?->generation,
            ];
        }, self::CHOICE_TTL_SECONDS);

        return $cached['themeId'] === null
            ? null
            : new ThemeChoiceData(themeId: $cached['themeId'], generation: (int) $cached['generation']);
    }
}

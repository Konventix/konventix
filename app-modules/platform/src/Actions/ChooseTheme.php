<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\UserThemeChoice;
use Konventix\Platform\Theming\ThemeSelectionResolver;

/**
 * Stores a signed-in member's theme for one brand (D-THM-07): one of the
 * brand's selectable themes, with the brand's current generation, or no
 * choice at all (null — the brand default). The generation is read under a
 * shared lock on the brand row, so a reset running at the same moment
 * (which holds an exclusive lock) is either fully before or fully after.
 */
final class ChooseTheme
{
    public function __construct(private readonly ThemeSelectionResolver $selection) {}

    public function handle(Brand $brand, string $userId, ?string $themeId): void
    {
        DB::transaction(function () use ($brand, $userId, $themeId): void {
            $generation = (int) Brand::query()->whereKey($brand->getKey())->sharedLock()->value('theme_generation');

            $existing = UserThemeChoice::withoutBrandScope()
                ->forBrand((string) $brand->getKey())
                ->where('user_id', $userId)
                ->first();

            if ($themeId === null) {
                $existing?->delete();

                return;
            }

            $selectable = $this->selection->selectableThemes($brand)
                ->map(static fn (Theme $theme): string => (string) $theme->getKey())
                ->all();

            if (! in_array($themeId, $selectable, true)) {
                throw ValidationException::withMessages(['themeId' => __('This theme is not offered here.')]);
            }

            $choice = $existing ?? new UserThemeChoice(['user_id' => $userId]);
            $choice->brand_id = (string) $brand->getKey();
            $choice->forceFill(['theme_id' => $themeId, 'generation' => $generation])->save();
        });
    }
}

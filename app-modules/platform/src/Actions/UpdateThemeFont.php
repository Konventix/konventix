<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Data\ThemeFontUpdateData;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * Changes a font's metadata (D-THM-03). Renaming the family of a font a
 * theme names is refused — that theme would silently lose the face; the
 * weights and styles may change, and the themes using the family get their
 * stylesheets compiled again.
 *
 * Capability: platform.manage-theme-catalogue (checked at the controller).
 */
final class UpdateThemeFont
{
    public function __construct(
        private readonly CompileThemeStylesheet $compile,
        private readonly ThemeUsage $usage,
    ) {}

    public function handle(ThemeFont $font, ThemeFontUpdateData $data): ThemeFont
    {
        $family = trim($data->family);

        if ($family !== $font->family && $this->usage->isFamilyInUse($font->family)) {
            throw ValidationException::withMessages([
                'family' => __('A theme uses the font family :family. Rename the family once no theme names it any more.', ['family' => $font->family]),
            ]);
        }

        return DB::transaction(function () use ($font, $data, $family): ThemeFont {
            $font->forceFill([
                'display_name' => trim($data->displayName),
                'family' => $family,
                'weights' => StoreThemeFont::weights($data->weights),
                'styles' => StoreThemeFont::styles($data->styles),
            ])->save();

            foreach ($this->usage->themesUsingFamily($family) as $theme) {
                $this->compile->handle($theme);
            }

            return $font;
        });
    }
}

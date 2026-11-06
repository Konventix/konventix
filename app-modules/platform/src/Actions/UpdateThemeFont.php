<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Data\ThemeFontUpdateData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * Changes a font's metadata (D-THM-03). Renaming the family of a font a
 * theme names is refused — that theme would silently lose the face; the
 * weights and styles may change, and the themes using the family get their
 * stylesheets compiled again.
 *
 * Capability: platform.manage-theme-catalogue (checked by the dispatcher).
 */
final class UpdateThemeFont implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageThemeCatalogue;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActAsOperator($actor);
    }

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

            AfterCommit::dispatch(new PlatformActionRecorded('platform.theme-font-updated', (string) $font->getKey(), null, ['family' => $family]));

            foreach ($this->usage->themesUsingFamily($family) as $theme) {
                $this->compile->handle($theme);
            }

            return $font;
        });
    }
}

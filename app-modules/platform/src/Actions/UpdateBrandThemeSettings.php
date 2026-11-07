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
use Konventix\Platform\Data\BrandThemeSettingsData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\EnsureBrandTheme;

/**
 * Saves a brand's theme settings (D-THM-06): the catalogue themes it offers
 * — in the given order, compiled catalogue themes only — and its default,
 * which is the brand theme or one of the offered themes (plan "Resolved"
 * 13). The offered rows are locked so `DeleteCatalogueTheme` cannot remove
 * one between the check and the save.
 *
 * Capability: platform.manage-brand-theme (checked by the dispatcher).
 */
final class UpdateBrandThemeSettings implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBrandTheme;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(private readonly EnsureBrandTheme $ensureBrandTheme) {}

    public function handle(Brand $brand, BrandThemeSettingsData $data): Brand
    {
        return DB::transaction(function () use ($brand, $data): Brand {
            $brandThemeId = (string) $this->ensureBrandTheme->handle($brand)->getKey();
            $offered = array_values(array_unique($data->offeredThemeIds));

            $found = Theme::query()
                ->catalogue()
                ->whereIn('id', $offered)
                ->whereNotNull('css_hash')
                ->lockForUpdate()
                ->pluck('id')
                ->map(strval(...))
                ->all();

            if (count($found) !== count($offered)) {
                throw ValidationException::withMessages([
                    'offeredThemeIds' => __('Only catalogue themes can be offered.'),
                ]);
            }

            $default = $data->defaultThemeId ?? $brandThemeId;

            if ($default !== $brandThemeId && ! in_array($default, $offered, true)) {
                throw ValidationException::withMessages([
                    'defaultThemeId' => __('The default theme has to be the brand theme or one of the offered themes.'),
                ]);
            }

            $brand->forceFill(['default_theme_id' => $default, 'offered_theme_ids' => $offered])->save();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.brand-theme-settings-saved', (string) $brand->getKey(), (string) $brand->getKey(), ['offered' => count($offered), 'default' => $default]));

            return $brand;
        });
    }
}

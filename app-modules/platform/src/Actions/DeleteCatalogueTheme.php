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
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeUsage;
use LogicException;

/**
 * Removes a catalogue theme (spec §4) — refused while any brand offers it
 * or wears it by default. Members who chose it while it was offered lose
 * that choice with the row (the foreign key cascades) and see their brand's
 * default (Review Focus 5). The row is locked, and
 * `UpdateBrandThemeSettings` locks the themes it offers, so a brand cannot
 * start offering it between the check and the delete.
 *
 * Capability: platform.manage-theme-catalogue (checked by the dispatcher).
 */
final class DeleteCatalogueTheme implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function __construct(private readonly ThemeUsage $usage) {}

    public function handle(Theme $theme): void
    {
        if (! $theme->isCatalogue()) {
            throw new LogicException('A brand theme goes with its brand.');
        }

        DB::transaction(function () use ($theme): void {
            $locked = Theme::query()->whereKey($theme->getKey())->lockForUpdate()->firstOrFail();
            $brands = $this->usage->brandsReferencing((string) $locked->getKey());

            if ($brands > 0) {
                throw ValidationException::withMessages([
                    'theme' => __('Brands still offer this theme or use it as their default (:count). Take it out of their theme settings first.', ['count' => $brands]),
                ]);
            }

            // The stylesheet lives on the row (ADR-0074) and goes with it.
            $locked->delete();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.theme-deleted', (string) $locked->getKey(), null, ['name' => $locked->name]));
        });
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\BrandThemeChoicesReset;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\UserThemeChoice;

/**
 * Sends every member of a brand back to its default theme (D-THM-06):
 * deletes the brand's stored choices and increments its generation, so a
 * choice from before the reset counts for nothing even where a copy of it
 * survives. The brand row is locked, so a member choosing at the same
 * moment lands either before the reset (and is reset) or after it (in the
 * new generation). Audit-logged after commit.
 *
 * Capability: platform.manage-brand-theme (checked by the dispatcher).
 */
final class ResetBrandThemeChoices implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(Brand $brand, ?string $actorUserId): int
    {
        $removed = DB::transaction(function () use ($brand, $actorUserId): int {
            $locked = Brand::query()->whereKey($brand->getKey())->lockForUpdate()->firstOrFail();

            $removed = UserThemeChoice::withoutBrandScope()->forBrand((string) $locked->getKey())->delete();
            $generation = (int) $locked->theme_generation + 1;

            $locked->forceFill(['theme_generation' => $generation])->save();

            AfterCommit::dispatch(new BrandThemeChoicesReset(
                brandId: (string) $locked->getKey(),
                actorUserId: $actorUserId,
                removedChoices: $removed,
                generation: $generation,
            ));

            return $removed;
        });

        $brand->refresh();

        return $removed;
    }
}

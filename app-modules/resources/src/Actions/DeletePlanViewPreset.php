<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Actions\Concerns\ChecksPlanViewPresetAuthor;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\PlanViewPreset;

/**
 * Deletes a saved view (D-RES-03). `view-resources` plus the row rule of
 * `RenamePlanViewPreset`: the author, or a holder of `manage-plans`. A view
 * is nobody's occupancy and no other row points at it, so it is deleted for
 * good, not archived; an open page that still lists it finds a 404 on its
 * next use.
 */
final class DeletePlanViewPreset implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use ChecksPlanViewPresetAuthor;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $preset = $arguments[0] ?? null;

        return $preset instanceof PlanViewPreset
            && $this->mayActOnRows($actor, $preset)
            && $this->mayChangePreset($actor, $preset);
    }

    public function handle(PlanViewPreset $preset): void
    {
        DB::transaction(function () use ($preset): void {
            $preset->delete();
        });
    }
}

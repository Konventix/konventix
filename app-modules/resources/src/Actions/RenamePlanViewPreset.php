<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Actions\Concerns\ChecksPlanViewPresetAuthor;
use Konventix\Resources\Data\PlanViewPresetRenameData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;

/**
 * Renames a saved view (D-RES-03). `view-resources` plus the row rule: the
 * author of the view, or a holder of `manage-plans` (`ChecksPlanViewPresetAuthor`).
 * The new name is unique on the plan like the first one was, without regard
 * to case — but the view's own current name is not a clash, so changing
 * "stage" to "Stage" is a rename.
 */
final class RenamePlanViewPreset implements AuthorizesRows, AuthorizingAction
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

    public function handle(PlanViewPreset $preset, PlanViewPresetRenameData $data): PlanViewPreset
    {
        return DB::transaction(function () use ($preset, $data): PlanViewPreset {
            Plan::withoutBrandScope()->whereKey($preset->plan_id)->lockForUpdate()->firstOrFail();

            $name = trim($data->name);

            $clash = PlanViewPreset::withoutBrandScope()
                ->where('plan_id', $preset->plan_id)
                ->whereKeyNot($preset->getKey())
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($clash) {
                throw ValidationException::withMessages([
                    'name' => __('This plan already has a saved view with this name.'),
                ]);
            }

            $preset->forceFill(['name' => $name])->save();

            return $preset;
        });
    }
}

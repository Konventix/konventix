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
use Konventix\Resources\Data\PlanViewPresetSaveData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Models\Station;

/**
 * "Save this view" on the organiser's plan view (D-RES-03): a named quarter
 * turn, pan and zoom of one plan, kept as a row of its own so the plan
 * document and its export stay untouched. `view-resources` is enough — it is
 * the capability of the page that offers the button — and the console brand
 * rule holds: the plan must be one of the person's brands.
 *
 * The name is unique per plan, compared without regard to case, and a plan
 * holds at most `MAX_PER_PLAN` views, so a list in a select stays a list. The
 * station, when one is named, must be a live station of this plan (a station
 * of another plan or brand is refused like a place id). The plan row is
 * locked for the checks, so two organisers saving "Stage" at once cannot both
 * pass; the unique index is the backstop.
 */
final class CreatePlanViewPreset implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    /** More than a person reads in a select; a ceiling against a runaway client. */
    public const int MAX_PER_PLAN = 50;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Plan $plan, PlanViewPresetSaveData $data, ?string $actorUserId): PlanViewPreset
    {
        return DB::transaction(function () use ($plan, $data, $actorUserId): PlanViewPreset {
            Plan::withoutBrandScope()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();

            $name = trim($data->name);

            $existing = PlanViewPreset::withoutBrandScope()->where('plan_id', $plan->getKey());

            if ((clone $existing)->count() >= self::MAX_PER_PLAN) {
                throw ValidationException::withMessages([
                    'name' => __('A plan holds at most :count saved views. Delete one first.', ['count' => self::MAX_PER_PLAN]),
                ]);
            }

            if ((clone $existing)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages([
                    'name' => __('This plan already has a saved view with this name.'),
                ]);
            }

            if ($data->stationId !== null && ! Station::withoutBrandScope()
                ->where('plan_id', $plan->getKey())
                ->whereKey($data->stationId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'stationId' => __('This station is not on the plan.'),
                ]);
            }

            $preset = new PlanViewPreset;
            $preset->forceFill([
                'brand_id' => $plan->brand_id,
                'plan_id' => $plan->getKey(),
                'name' => $name,
                'quarter_turns' => $data->quarterTurns,
                'pan_x' => $data->panX,
                'pan_y' => $data->panY,
                'zoom' => $data->zoom,
                'station_id' => $data->stationId,
                'created_by' => $actorUserId,
            ])->save();

            return $preset;
        });
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\PlanPublished;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Plans\StationProjector;

/**
 * Makes a plan visible to the picker (design §6.4): sets `published_at` and
 * re-derives `is_published` on the plan's live places, because that flag is
 * the projection's copy of the plan's state (§4.2) and the picker reads only
 * the projection. The plan's stations follow the same flag and each one is
 * announced as `StationChanged` (ADR-0086). Idempotent — publishing a
 * published plan changes nothing and emits nothing. Soft-deleted places stay
 * as they are: history.
 */
final class PublishPlan implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(
        private readonly StationProjector $stations,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManagePlans;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Plan $plan): Plan
    {
        return DB::transaction(function () use ($plan): Plan {
            Plan::withoutBrandScope()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $plan->refresh();

            if ($plan->published_at !== null) {
                return $plan;
            }

            $plan->forceFill(['published_at' => now()])->save();

            Resource::withoutBrandScope()
                ->where('plan_id', $plan->id)
                ->update(['is_published' => true]);

            $stationEvents = $this->stations->publish($plan, published: true);

            AfterCommit::dispatch(new PlanPublished(planId: $plan->id, eventId: $plan->event_id, brandId: $plan->brand_id));

            foreach ($stationEvents as $stationEvent) {
                AfterCommit::dispatch($stationEvent);
            }

            return $plan;
        });
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\ResourcesActionRecorded;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceEventVenue;

/**
 * Moves a plan to another venue of its event (#378) — the editor's header
 * edit. The places carry the venue as a copy (`SavePlan::project()`), so the
 * same transaction rewrites every place of the plan, soft-deleted ones
 * included: a restored place must not come back in the old hall.
 *
 * Only venues Resources has projected for the plan's event are valid
 * (ADR-0004); null clears the venue. No version bump and no document
 * change: the venue is header data, not geometry.
 */
final class ChangePlanVenue implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManagePlans;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Plan $plan, ?string $venueId): Plan
    {
        return DB::transaction(function () use ($plan, $venueId): Plan {
            // Lock order plan, then resources, like SavePlan and
            // UnpublishPlan: a concurrent save cannot project places with
            // the old venue after this commit.
            Plan::withoutBrandScope()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();
            $plan->refresh();

            $venueId = self::resolve($plan->brand_id, $plan->event_id, $venueId, useDefault: false);

            $plan->forceFill(['venue_id' => $venueId])->save();

            Resource::withoutBrandScope()
                ->withTrashed()
                ->where('plan_id', $plan->getKey())
                ->update(['venue_id' => $venueId]);

            ResourcesActionRecorded::dispatch('resources.plan-venue-changed', (string) $plan->getKey(), $plan->brand_id, ['event_id' => $plan->event_id, 'venue_id' => $venueId]);

            return $plan;
        });
    }

    /**
     * The venue to store: the given one when the event has it, the event's
     * primary one when none is given and `$useDefault` is set, otherwise
     * null. A venue the event does not have is a field error.
     */
    public static function resolve(string $brandId, string $eventId, ?string $venueId, bool $useDefault): ?string
    {
        $venues = ResourceEventVenue::forEvent($brandId, $eventId)->get();

        if ($venueId === null) {
            return $useDefault ? $venues->firstWhere('is_primary', true)?->venue_id : null;
        }

        if (! $venues->contains('venue_id', $venueId)) {
            throw ValidationException::withMessages([
                'venueId' => __('This venue is not assigned to the event.'),
            ]);
        }

        return $venueId;
    }
}

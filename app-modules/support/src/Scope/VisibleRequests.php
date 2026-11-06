<?php

declare(strict_types=1);

namespace Konventix\Support\Scope;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Support\Models\SupportRequest;

/**
 * Which support requests a console actor may see and act on (#163, #370) —
 * the rule `SupportRequestAdminController::visibleRequests()` applied before
 * ADR-0015, stated once for every Query (builder form) and every console
 * Action (row form).
 *
 * `SupportRequest` carries `filed_on_brand_id`, not `brand_id` (ADR-0050 §1),
 * so neither `BrandScope` nor the dispatcher's brand guard ever narrows it.
 * An operator user (`ConsoleScope::allBrandsAllowed()`) sees every request,
 * the brandless console reports included; a brand user sees the requests
 * filed on the brand they work in and the console reports they filed
 * themselves; a system actor sees everything (jobs and listeners are
 * greppable by their `support:` name); a token sees the brands of its operator
 * and no brandless report (#683).
 */
final class VisibleRequests
{
    /**
     * @param  Builder<SupportRequest>  $query
     * @return Builder<SupportRequest>
     */
    public static function narrow(Builder $query, Actor $actor): Builder
    {
        if ($actor->type === ActorType::System) {
            return $query;
        }

        // A token (#683) holds roles at the operator, so it reaches the brands of
        // that operator and nothing beyond: no brandless console report, which
        // belongs to no brand and is the operator's own triage. It is the
        // brand list that bounds it, because `allBrandsAllowed()` returns every
        // row, other operators' included (#676).
        if ($actor->type === ActorType::ApiToken) {
            return $query->whereIn('filed_on_brand_id', app(ConsoleScope::class)->brandIds());
        }

        $scope = app(ConsoleScope::class);

        if ($scope->allBrandsAllowed()) {
            return $query;
        }

        return $query->where(fn (Builder $nested) => self::orOwnConsoleReport(
            $nested->whereIn('filed_on_brand_id', $scope->brandIds()),
            $actor,
        ));
    }

    /**
     * A brand user may also read a report they filed themselves on the
     * operator console: it carries no brand, so the brand match misses it.
     *
     * @param  Builder<SupportRequest>  $query
     * @return Builder<SupportRequest>
     */
    public static function orOwnConsoleReport(Builder $query, Actor $actor): Builder
    {
        if ($actor->type !== ActorType::User) {
            return $query;
        }

        return $query->orWhere(fn (Builder $own) => $own->whereNull('filed_on_brand_id')->where('user_id', $actor->id));
    }

    /**
     * The row form of the same rule. Attributes are read raw: the model is
     * strict, and a stale instance must not throw on a missing attribute.
     */
    public static function allows(Actor $actor, SupportRequest $request): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        if ($actor->type === ActorType::ApiToken) {
            $brandId = $request->getAttributes()['filed_on_brand_id'] ?? null;

            return $brandId !== null && app(ConsoleScope::class)->allows((string) $brandId);
        }

        $scope = app(ConsoleScope::class);

        if ($scope->allBrandsAllowed()) {
            return true;
        }

        $attributes = $request->getAttributes();
        $brandId = $attributes['filed_on_brand_id'] ?? null;

        if ($brandId !== null) {
            return $scope->allows((string) $brandId);
        }

        $filedBy = $attributes['user_id'] ?? null;

        return $filedBy !== null && (string) $filedBy === $actor->id;
    }
}

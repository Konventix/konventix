<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Retention rules (step-5 Task 7 ruling 3). `[0]` the brand filter (the
 * operator-wide rules stay listed under it), `[1]` `bool $writableOnly`: the
 * list shows a brand user their brands' rules and the operator-wide ones; the
 * update's finder only their brands' (404 otherwise, as before).
 *
 * @implements Query<RetentionRule>
 */
final class RetentionRulesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageRetentionRules;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandFilter = $arguments[0] ?? null;
        $writableOnly = (bool) ($arguments[1] ?? false);
        $scope = app(ConsoleScope::class);
        $narrow = $actor->type !== ActorType::System && ! $scope->allBrandsAllowed();
        // An unresolved scope reaches no brand: only the operator-wide rules remain.
        $brandIds = $scope->isResolved() ? $scope->brandIds() : [];

        return RetentionRule::query()
            ->when($narrow && ! $writableOnly, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('brand_id')->orWhereIn('brand_id', $brandIds),
            ))
            ->when($narrow && $writableOnly, fn (Builder $query) => $query->whereIn('brand_id', $brandIds))
            ->when(is_string($brandFilter) && $brandFilter !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('brand_id')->orWhere('brand_id', $brandFilter),
            ));
    }
}

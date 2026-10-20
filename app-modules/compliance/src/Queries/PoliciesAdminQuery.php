<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The policy console's list and the editor's finder (step-5 Task 6 ruling 1):
 * a brand user reads their brands' texts and the operator-wide ones their
 * brands inherit, never a sibling's (#163, #370); an operator user reads all.
 * Arguments: `?string $brandFilter` (an operator-wide text stays listed under
 * a brand filter: every brand inherits it until it publishes its own),
 * `?string $search` (name, slug).
 *
 * @implements Query<Policy>
 */
final class PoliciesAdminQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewPolicies;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandFilter = $arguments[0] ?? null;
        $search = $arguments[1] ?? null;
        $scope = app(ConsoleScope::class);
        $narrow = $actor->type !== ActorType::System && ! $scope->allBrandsAllowed();
        // An unresolved scope reaches no brand: only the operator-wide rows remain.
        $brandIds = $scope->isResolved() ? $scope->brandIds() : [];

        return Policy::query()->withoutGlobalScope(BrandScope::class)
            ->when($narrow, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('brand_id')->orWhereIn('brand_id', $brandIds),
            ))
            ->when(is_string($brandFilter) && $brandFilter !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('brand_id')->orWhere('brand_id', $brandFilter),
            ))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';

                $query->where(fn (Builder $inner) => $inner->where('name', 'ilike', $term)->orWhere('slug', 'ilike', $term));
            });
    }
}

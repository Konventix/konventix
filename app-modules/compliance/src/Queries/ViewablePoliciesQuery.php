<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Concerns\ReadsApiVisiblePolicies;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * Token API: the policies a token may read (#740), under `ViewPolicies`.
 * Its brands' own texts, and the operator-wide ones only for an
 * operator-level token, as the writing finders (`ReadsApiVisiblePolicies`).
 * Arguments: `?string $brandId` (an operator-wide text stays listed under a
 * brand), `?string $search` (name, slug).
 *
 * @implements Query<Policy>
 */
final class ViewablePoliciesQuery implements Query
{
    use ReadsApiVisiblePolicies;

    public static function capability(): BackedEnum
    {
        return Permission::ViewPolicies;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = $arguments[0] ?? null;
        $search = $arguments[1] ?? null;

        return $this->visiblePolicies()
            ->when(is_string($brandId) && $brandId !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('brand_id')->orWhere('brand_id', $brandId),
            ))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';

                $query->where(fn (Builder $inner) => $inner->where('name', 'ilike', $term)->orWhere('slug', 'ilike', $term));
            });
    }
}

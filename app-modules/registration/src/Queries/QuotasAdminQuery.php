<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Quota;

/**
 * The quota console's list (ADR-0005, ADR-0029, addendum §2.3), behind
 * `registration.manage-quotas` — not the token API's `QuotasQuery`, which
 * keeps `view-registrations`. The navigation entry "Quotas" names this
 * Query.
 *
 * Arguments: `[0]` brand ULIDs (narrowed to the console scope), `[1]` the
 * search term. The types drawing on each quota ride along by name, escaped
 * per relation, in one eager load for the page — "how many places are left"
 * is only answerable together with "for whom".
 *
 * @implements Query<Quota>
 */
final class QuotasAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageQuotas;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);
        $search = $arguments[1] ?? null;

        return Quota::withoutBrandScope()
            ->whereIn((new Quota)->qualifyColumn('brand_id'), $brandIds)
            ->when(is_string($search) && $search !== '', fn ($query) => $query->where((new Quota)->qualifyColumn('name'), 'ilike', '%'.$search.'%'))
            ->with(['registrationTypes' => fn ($query) => $query
                ->withoutGlobalScope(BrandScope::class)
                ->orderBy('registration_types.name')]);
    }
}

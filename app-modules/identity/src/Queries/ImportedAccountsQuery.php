<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Actions\Imports\ImportAccount;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;

/**
 * The accounts one source imported into one brand, with the reference they
 * came in under (the import wrapper reads it back to verify).
 *
 * @implements Query<User>
 */
final class ImportedAccountsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        [$source, $brandId] = $arguments;

        return User::query()
            ->join('external_references as r', 'r.entity_id', '=', 'users.id')
            ->where('r.entity_type', ImportAccount::ENTITY)
            ->where('r.source', $source)
            ->where('r.brand_id', $brandId)
            ->select('users.*', 'r.reference')
            ->selectRaw('exists (select 1 from brand_memberships bm where bm.user_id = users.id and bm.brand_id = ?) as is_member', [$brandId])
            // The brand's roles read straight from the pivot: spatie's `roles`
            // relation filters on the request's team (the operator), not the brand.
            ->selectRaw("(select coalesce(json_agg(ro.default_key order by ro.default_key) filter (where ro.default_key is not null), '[]'::json) from model_has_roles mhr join roles ro on ro.id = mhr.role_id where mhr.model_id = users.id and mhr.model_type = ? and mhr.brand_id = ?) as role_keys", [(new User)->getMorphClass(), $brandId])
            ->with('socialIdentities')
            ->orderBy('users.id');
    }
}

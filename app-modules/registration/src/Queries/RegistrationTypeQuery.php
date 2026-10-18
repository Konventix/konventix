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
use Konventix\Registration\Models\RegistrationType;

/**
 * One registration type for the console's editor and its save (addendum
 * §2.3), behind `registration.manage-registration-types`. Argument `[0]`:
 * brand ULIDs, narrowed to the console scope; the caller pins the id with
 * `whereKey()->firstOrFail()`. The quotas and conditions it holds ride
 * along, escaped per relation: `BrandScope` re-applies on the *related*
 * model in a relation load and reads nothing on the admin host (.ai/rules).
 *
 * @implements Query<RegistrationType>
 */
final class RegistrationTypeQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRegistrationTypes;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return RegistrationType::withoutBrandScope()
            ->whereIn((new RegistrationType)->qualifyColumn('brand_id'), $brandIds)
            ->with([
                'quotas' => fn ($query) => $query->withoutGlobalScope(BrandScope::class),
                'entryConditions' => fn ($query) => $query->withoutGlobalScope(BrandScope::class),
            ]);
    }
}

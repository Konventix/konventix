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
use Konventix\Registration\Models\EntryCondition;

/**
 * One entry condition for the console's editor, its save and its archive
 * (addendum §2.3), behind `registration.manage-entry-conditions`. Argument
 * `[0]`: brand ULIDs, narrowed to the console scope; the caller pins the id.
 * The types demanding it (by name) and the number of declarations resting on
 * it ride along, both escaped per relation — the count used to re-apply
 * `BrandScope` and read 0 on the admin host (.ai/rules).
 *
 * @implements Query<EntryCondition>
 */
final class EntryConditionQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntryConditions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return EntryCondition::withoutBrandScope()
            ->whereIn((new EntryCondition)->qualifyColumn('brand_id'), $brandIds)
            ->with(['registrationTypes' => fn ($query) => $query
                ->withoutGlobalScope(BrandScope::class)
                ->orderBy('registration_types.name')])
            ->withCount(['assertions' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);
    }
}

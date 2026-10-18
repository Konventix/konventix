<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\EntryCondition;

/**
 * The entry-condition console's list (ADR-0066 §9.1, addendum §2.3), behind
 * `registration.manage-entry-conditions` (D-REG-24). The navigation entry
 * "Entry conditions" names this Query.
 *
 * Arguments: `[0]` brand ULIDs (narrowed to the console scope), `[1]` the
 * event filter — a condition without an event applies to every event of its
 * brand, so it stays in — `[2]` the search term (name or key), `[3]` `true`
 * to include archived conditions. Each row carries `types_count`, the types
 * demanding it (a pivot count: a condition's types share its brand).
 *
 * @implements Query<EntryCondition>
 */
final class EntryConditionsQuery implements Query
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
        $eventId = $arguments[1] ?? null;
        $search = $arguments[2] ?? null;
        $withArchived = ($arguments[3] ?? false) === true;

        $conditions = (new EntryCondition)->getTable();

        return EntryCondition::withoutBrandScope()
            ->select("{$conditions}.*")
            ->addSelect(['types_count' => DB::table('registration_type_entry_condition')
                ->selectRaw('count(*)')
                ->whereColumn('registration_type_entry_condition.entry_condition_id', "{$conditions}.id")])
            ->whereIn("{$conditions}.brand_id", $brandIds)
            ->when(is_string($search) && $search !== '', function ($query) use ($search, $conditions): void {
                $term = '%'.$search.'%';
                $query->where(fn ($inner) => $inner->where("{$conditions}.name", 'ilike', $term)->orWhere("{$conditions}.key", 'ilike', $term));
            })
            ->when(is_string($eventId), fn ($query) => $query->where(
                fn ($inner) => $inner->where("{$conditions}.event_id", $eventId)->orWhereNull("{$conditions}.event_id"),
            ))
            ->unless($withArchived, fn ($query) => $query->whereNull("{$conditions}.archived_at"));
    }
}

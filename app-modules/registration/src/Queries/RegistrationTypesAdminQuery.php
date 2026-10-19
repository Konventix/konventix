<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * The registration-type console's list (ADR-0005, ADR-0029, addendum §2.3),
 * behind `registration.manage-registration-types` — not the token API's
 * `RegistrationTypesQuery`, which keeps `view-registrations`. The navigation
 * entry "Registration types" names this Query.
 *
 * Arguments: `[0]` brand ULIDs (narrowed to the console scope), `[1]` the
 * event filter, `[2]` the search term, `[3]` the sort
 * (`{column, direction}`; an unknown column or direction falls
 * back, see `SORT_COLUMNS`; `event` sorts by the event's start, newest first
 * by default, event-less types last in both directions). Each row carries
 * `registrations_count`. Escapes `BrandScope` (ADR-0029); the counted
 * subselect too.
 *
 * @implements Query<RegistrationType>
 */
final class RegistrationTypesAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    /**
     * The columns the console list may be ordered by.
     */
    public const array SORT_COLUMNS = ['event', 'name', 'settlement', 'approval', 'created_at'];

    public static function capability(): BackedEnum
    {
        return Permission::ManageRegistrationTypes;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);
        $eventId = $arguments[1] ?? null;
        $search = $arguments[2] ?? null;
        $requested = is_array($arguments[3] ?? null) ? $arguments[3] : [];
        $column = $requested['column'] ?? null;

        // The Query is the authority on what may be ordered by, and in which
        // direction: an unknown column falls back to the default sort, an
        // unknown direction to ascending (newest first for the event sort).
        if (! is_string($column) || ! in_array($column, self::SORT_COLUMNS, true)) {
            $column = 'event';
            $requested = [];
        }

        $direction = is_string($requested['direction'] ?? null) ? strtolower($requested['direction']) : null;

        /** @var array{column: string, direction: 'asc'|'desc'} $sort */
        $sort = [
            'column' => $column,
            'direction' => in_array($direction, ['asc', 'desc'], true) ? $direction : ($column === 'event' ? 'desc' : 'asc'),
        ];

        $types = (new RegistrationType)->getTable();
        $registrations = (new Registration)->getTable();

        return RegistrationType::withoutBrandScope()
            ->select("{$types}.*")
            ->addSelect(['registrations_count' => Registration::withoutBrandScope()
                ->selectRaw('count(*)')
                ->whereColumn("{$registrations}.registration_type_id", "{$types}.id")])
            ->whereIn("{$types}.brand_id", $brandIds)
            ->when(is_string($search) && $search !== '', fn ($query) => $query->where("{$types}.name", 'ilike', '%'.$search.'%'))
            ->when(is_string($eventId), fn ($query) => $query->where("{$types}.event_id", $eventId))
            ->when($sort['column'] === 'event', function ($query) use ($sort, $types): void {
                $startsAt = fn () => EventSummary::withoutBrandScope()
                    ->whereColumn('event_id', "{$types}.event_id")
                    ->limit(1);

                // Event-less types (summary not arrived) sort last in both
                // directions: a "has no start" key first, the start second.
                $query
                    ->orderBy($startsAt()->selectRaw('starts_at is null'))
                    ->orderBy($startsAt()->select('starts_at'), $sort['direction'])
                    ->orderBy("{$types}.name");
            })
            ->when($sort['column'] !== 'event', fn ($query) => $query->orderBy("{$types}.{$sort['column']}", $sort['direction']));
    }
}

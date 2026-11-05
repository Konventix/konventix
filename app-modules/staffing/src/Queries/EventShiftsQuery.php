<?php

declare(strict_types=1);

namespace Konventix\Staffing\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Staffing\Concerns\NarrowsToConsoleScope;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;

/**
 * The shifts of one event by start, for the token API's shift list and roster
 * (#659), optionally narrowed to a team (argument `[1]`, a team id) and to a
 * state (argument `[2]`: `draft`, `published` or `cancelled`). The argument
 * `[0]` is the `EventSummary` the caller has already resolved in the console
 * scope; the builder is pinned to its brand and event, which is the row
 * authorization (ADR-0015 "Reads"). Ordered by start and id, so a cursor is
 * stable. Escapes `BrandScope` (ADR-0010).
 *
 * @implements Query<Shift>
 */
final class EventShiftsQuery implements Query
{
    use NarrowsToConsoleScope;

    public const array STATES = ['draft', 'published', 'cancelled'];

    public static function capability(): BackedEnum
    {
        return Permission::ViewRoster;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $event */
        $event = $arguments[0];
        $team = $arguments[1] ?? null;
        $state = $arguments[2] ?? null;

        return Shift::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$event->brand_id]))
            ->where('event_id', $event->event_id)
            ->when(is_string($team) && $team !== '', fn (Builder $query) => $query->where('team_id', $team))
            ->when($state === 'draft', fn (Builder $query) => $query->whereNull('published_at')->whereNull('cancelled_at'))
            ->when($state === 'published', fn (Builder $query) => $query->whereNotNull('published_at')->whereNull('cancelled_at'))
            ->when($state === 'cancelled', fn (Builder $query) => $query->whereNotNull('cancelled_at'))
            ->orderBy('starts_at')
            ->orderBy('id');
    }
}

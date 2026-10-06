<?php

declare(strict_types=1);

namespace Konventix\Agenda\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One event's programme items, raw rows in editor order (not the grid:
 * `ProgrammeBuilder` renders published ones). Scoped to this event *and*
 * this brand, so an item id from another event is not this editor's to
 * publish, cancel or delete: `->findOrFail($id)` on this builder is the
 * console's item finder. Argument `[0]` is the resolved `EventSummary`.
 *
 * @implements Query<AgendaItem>
 */
final class AgendaItemsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $summary */
        $summary = $arguments[0];

        return AgendaItem::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderByRaw('coalesce(starts_at, ends_at) asc nulls last')
            ->orderBy('id');
    }
}

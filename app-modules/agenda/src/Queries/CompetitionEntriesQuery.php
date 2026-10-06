<?php

declare(strict_types=1);

namespace Konventix\Agenda\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Models\CompetitionEntry;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The organizer's competition selection for one event, in the organizer's
 * order (timetable design §4.5). Argument `[0]` is the resolved `EventSummary`.
 *
 * @implements Query<CompetitionEntry>
 */
final class CompetitionEntriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $summary */
        $summary = $arguments[0];

        return CompetitionEntry::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderBy('position')
            ->orderBy('id');
    }
}

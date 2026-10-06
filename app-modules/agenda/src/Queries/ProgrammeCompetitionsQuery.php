<?php

declare(strict_types=1);

namespace Konventix\Agenda\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Models\ProgrammeCompetition;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * Agenda's read model of the event's announced competitions, by start (those
 * without one last) and name. Argument `[0]` is the resolved `EventSummary`.
 *
 * @implements Query<ProgrammeCompetition>
 */
final class ProgrammeCompetitionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $summary */
        $summary = $arguments[0];

        return ProgrammeCompetition::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderByRaw('starts_at asc nulls last')
            ->orderBy('name');
    }
}

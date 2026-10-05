<?php

declare(strict_types=1);

namespace Konventix\Agenda\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The events a visitor of this brand's host may look up a programme for: the
 * read model under the ambient `BrandScope`, which is exactly the right
 * filter on the brand's own host (two brands may hold one slug, ADR-0010).
 *
 * A participant surface (spec D2): any signed-in person holds
 * `Capability::Authenticated`; a visitor reads as the named
 * `agenda:public` system actor, which passes every capability check — so
 * the builder itself carries the public rule, the same one
 * `EventSummary::publicProgrammeStates()` states: a draft event's schedule is a
 * workbench. A refusal is "no row", which the controller answers with 404.
 *
 * @implements Query<EventSummary>
 */
final class ProgrammeEventsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return EventSummary::query()->whereIn('state', EventSummary::publicProgrammeStates());
    }
}

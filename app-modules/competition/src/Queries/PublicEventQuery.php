<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The events whose tournaments are public (design §10; ADR-0015 step 4,
 * R27): Competition's own `EventSummary` with a projected name and a public
 * lifecycle state, under the ambient brand scope (Event's model is out of
 * reach, ADR-0004). `/events/{slug}/tournaments` and every page below it
 * find their event here. A visitor reads as `competition:public`, a
 * signed-in person as themselves; the answer is the same.
 *
 * @implements Query<EventSummary>
 */
final class PublicEventQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return EventSummary::query()->publiclyVisible();
    }
}

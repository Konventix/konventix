<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The events whose server page resolves (#760): GameOps' own `EventSummary`
 * with a projected name and a published or running state, under the ambient
 * brand scope. A draft, a concluded event and another brand's event are not
 * here, so the page is a 404 for them. A visitor reads as a named system
 * actor, a signed-in person as themselves; the answer is the same.
 *
 * @implements Query<EventSummary>
 */
final class PlayableEventQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return EventSummary::query()
            ->whereNotNull('name')
            ->whereIn('state', EventSummary::PLAYABLE_STATES);
    }
}

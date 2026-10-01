<?php

declare(strict_types=1);

namespace Konventix\Event\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The brand's events, newest first, with their venues loaded for the
 * primary one. The request's brand scope is the row-level authorization.
 *
 * @implements Query<Event>
 */
final class EventsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewEvents;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Event::query()->with('venues')->orderByDesc('starts_at')->orderBy('id');
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Gallery\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * Gallery's own read model of Event, for the console's event names and the
 * editor's event picker, narrowed to the brands of the console scope (argument
 * `[0]`). Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<EventSummary>
 */
final class EventSummariesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return EventSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

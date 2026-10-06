<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Models\EventSummary;

/**
 * The events an organizer may choose sponsors for: Sponsoring's own read
 * model of Event, narrowed to the brands of the console scope (argument
 * `[0]`, `ConsoleScope::brandIds()`). Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<EventSummary>
 */
final class EventSummariesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::SelectEventSponsors;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return EventSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

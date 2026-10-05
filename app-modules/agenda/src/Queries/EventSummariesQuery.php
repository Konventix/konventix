<?php

declare(strict_types=1);

namespace Konventix\Agenda\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The events whose programme this console user may edit: Agenda's own read
 * model of Event, narrowed to the brands the console scope allows (argument
 * `[0]`, `ConsoleScope::brandIds()`). The brand list *is* the row
 * authorization (ADR-0015 "Reads"). Escapes `BrandScope` itself: the admin
 * host resolves no brand and the scope hardens to zero rows (ADR-0029).
 *
 * @implements Query<EventSummary>
 */
final class EventSummariesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return EventSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

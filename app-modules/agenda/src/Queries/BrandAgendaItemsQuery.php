<?php

declare(strict_types=1);

namespace Konventix\Agenda\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The programme items of every event of the given brands (argument `[0]`: list
 * of brand ULIDs), behind `agenda.manage-agenda` like the editor's own
 * `AgendaItemsQuery`. It exists for the console search (#677), which has no
 * single event to start from: the editor lists one event's items, and this
 * reads across events, so the caller pins `event_id` on top when the person
 * picked an event. It narrows the brands to the console scope itself, because
 * a Query is the only line of defence of a read (a person whose scope is not
 * resolved reads nothing). Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<AgendaItem>
 */
final class BrandAgendaItemsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        if ($actor->type !== ActorType::System) {
            $scope = app(ConsoleScope::class);
            $brandIds = $scope->isResolved()
                ? array_values(array_filter($brandIds, static fn (string $brandId): bool => $scope->allows($brandId)))
                : [];
        }

        return AgendaItem::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

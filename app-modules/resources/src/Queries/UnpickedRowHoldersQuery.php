<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Support\UnseatedTickets;

/**
 * The organiser's list of row tickets without a seat (#614, D-RES-13, design
 * §8): one line per live ticket of a row ticket that has no seat bound to it,
 * for one event — `UnseatedTickets`' definition, the reminders' too. Only
 * tickets of a claim that holds its row (`placed`, a `seat_row_id`, no
 * amendment): a row ticket without a row is the unplaced list's case, and
 * "pick your seat in row ?" would be nonsense.
 *
 * Each row is the ticket (a `ResourceAdmission`) carrying, as selected
 * attributes, `claim_id`, `row_id`, `row_label` and `group_name` of its claim,
 * ordered by the row's label and the ticket's id. The holder, the buyer and
 * the last reminder are `Support\RowTicketListsReader`'s to add.
 *
 * Arguments: `[0]` the list of brand ULIDs (`ConsoleScope::brandIds()`), `[1]`
 * the event ULID. Brand scope is lifted on purpose (the console has no brand)
 * and replaced by the explicit brand list, narrowed to the console scope
 * (`NarrowsToConsoleScope`): a hand-crafted call cannot read a brand the
 * caller does not work in.
 *
 * @implements Query<ResourceAdmission>
 */
final class UnpickedRowHoldersQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $requested */
        $requested = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $requested);
        $eventId = (string) ($arguments[1] ?? '');

        return UnseatedTickets::constrain(ResourceAdmission::withoutBrandScope()
            ->join('resource_claims as c', function (JoinClause $join): void {
                $join->on('c.brand_id', '=', 'resource_admissions.brand_id')
                    ->on('c.registration_id', '=', 'resource_admissions.registration_id');
            })
            ->join('resource_seat_rows as r', 'r.id', '=', 'c.seat_row_id')
            ->whereIn('resource_admissions.brand_id', $brandIds)
            ->where('c.event_id', $eventId)
            ->where('c.state', ClaimState::Placed->value)
            ->whereNull('c.amendment_id')
            ->whereNotNull('c.row_seats_min')
            ->select('resource_admissions.*')
            ->selectRaw('c.id as claim_id, r.id as row_id, r.label as row_label, c.group_name as group_name'))
            ->orderBy('r.label')
            ->orderBy('resource_admissions.id');
    }
}

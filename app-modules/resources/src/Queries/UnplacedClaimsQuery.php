<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The seat claims of one event that still need an orga's hand (#279): state
 * `unplaced`, plus a `placed` claim holding fewer occupying bookings than
 * its quantity (a partially placed group). Oldest first — except a row
 * ticket whose confirmation found no row (ADR-0090, R1), which leads.
 *
 * Arguments: `[0]` the list of brand ULIDs (`ConsoleScope::brandIds()`),
 * `[1]` the event ULID. Brand scope is lifted on purpose (the console has
 * no brand) and replaced by the explicit brand list. The brand list is narrowed
 * to the console scope (`NarrowsToConsoleScope`): a hand-crafted call cannot
 * read a brand the caller does not work in.
 *
 * @implements Query<ResourceClaim>
 */
final class UnplacedClaimsQuery implements Query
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
        $occupying = BookingState::occupyingValues();
        $marks = implode(',', array_fill(0, count($occupying), '?'));

        return ResourceClaim::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('event_id', $eventId)
            ->where(function (Builder $query) use ($occupying, $marks): void {
                $query->where('state', ClaimState::Unplaced->value)
                    ->orWhere(function (Builder $partial) use ($occupying, $marks): void {
                        $partial->where('state', ClaimState::Placed->value)
                            ->whereRaw(
                                "(select count(*) from resource_bookings b where b.claim_id = resource_claims.id and b.state in ({$marks})) < resource_claims.quantity",
                                $occupying,
                            );
                    });
            })
            // A row ticket whose confirmation found no row comes first
            // (ADR-0090, design §6.4, R1): paid or owed, and no seat at all.
            ->orderByRaw('(row_seats_min IS NOT NULL AND confirmed_at IS NOT NULL) DESC')
            ->orderBy('created_at')
            ->orderBy('id');
    }
}

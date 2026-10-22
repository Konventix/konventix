<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The row tickets of one event for the organiser's Row tickets tab (ADR-0090,
 * design §7.4): every row claim that is not released — seated, held at
 * checkout, waiting for approval or a payment, or without a row — the ones
 * without a row first (R1), then oldest first.
 *
 * Arguments: `[0]` the brand ULIDs (`ConsoleScope::brandIds()`), narrowed to
 * the console scope (`NarrowsToConsoleScope`), `[1]` the event ULID. Brand
 * scope is lifted on purpose (the console has no brand) and replaced by the
 * explicit brand list.
 *
 * @implements Query<ResourceClaim>
 */
final class RowClaimsAdminQuery implements Query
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

        return ResourceClaim::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, $requested))
            ->where('event_id', (string) ($arguments[1] ?? ''))
            ->rowClaims()
            ->where('state', '!=', ClaimState::Released->value)
            ->orderByRaw('(state = ? AND confirmed_at IS NOT NULL) DESC', [ClaimState::Unplaced->value])
            ->orderBy('created_at')
            ->orderBy('id');
    }
}

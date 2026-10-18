<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The event of an Einlass setup tab (Devices, Checkpoints, Door checks) as
 * Admission knows it, narrowed to the given brands (argument `[0]`: list of
 * brand ULIDs) within the console scope. The brand list *is* the row
 * authorization (ADR-0015 "Reads"); an empty list reads nothing. Escapes
 * `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<EventSummary>
 */
final class EntranceSetupEventQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return EventSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

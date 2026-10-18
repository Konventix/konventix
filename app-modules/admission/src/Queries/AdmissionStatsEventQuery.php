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
 * The event of the admission stats endpoint (the event dashboard's
 * `admission/EventStatsCard`) as Admission knows it, narrowed to the given
 * brands (argument `[0]`: list of brand ULIDs) within the console scope, so
 * an event outside the scope or one Admission has no summary of reads 404
 * (#329 final review I2). Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<EventSummary>
 */
final class AdmissionStatsEventQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewAdmissions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return EventSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

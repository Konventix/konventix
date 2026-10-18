<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One ticket as the console's ticket page and its check-in / check-out find
 * it (attendee-list design §4.3, §4.4): the admissions of the given brands
 * (argument `[0]`: list of brand ULIDs) within the console scope; the caller
 * pins the id. A ticket of a brand outside the scope reads 404. Escapes
 * `BrandScope` (ADR-0029).
 *
 * @implements Query<Admission>
 */
final class AttendeeTicketQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::CheckInAttendees;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return Admission::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

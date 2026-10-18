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
 * The ticket a badge is printed for (D-ADM-05), narrowed to the given brands
 * (argument `[0]`: list of brand ULIDs) within the console scope. Its
 * capability is `print-badge`, not a management one: door and desk staff
 * print badges all day. Run first, so an account without the capability
 * reads 403 whatever ULID it asks for, and a foreign ticket 404 before
 * `IssueBadge` writes anything (addendum §3.3).
 *
 * @implements Query<Admission>
 */
final class BadgeAdmissionQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::PrintBadge;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return Admission::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}

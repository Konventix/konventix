<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\RetentionClock;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The running retention clocks — the console counts them.
 *
 * @implements Query<RetentionClock>
 */
final class RetentionClocksQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageRetentionRules;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return RetentionClock::query();
    }
}

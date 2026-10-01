<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Quota;

/**
 * The brand's quotas with the ids of the types drawing on them.
 *
 * @implements Query<Quota>
 */
final class QuotasQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Quota::query()->with('registrationTypes:id')->orderBy('name')->orderBy('id');
    }
}

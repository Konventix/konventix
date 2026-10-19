<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\RequiresStringArgument;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Quota;

/**
 * The quota a token-API link names (`PUT …/quotas/{quota}/registration-types`,
 * addendum §2.3), behind the route's capability `manage-quotas`. Argument
 * `[0]`: the quota ULID (the controller checks the shape first). `BrandScope`
 * narrows to the token's brand.
 *
 * @implements Query<Quota>
 */
final class ApiQuotaQuery implements Query
{
    use RequiresStringArgument;

    public static function capability(): BackedEnum
    {
        return Permission::ManageQuotas;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Quota::query()->whereKey($this->stringArgument($arguments[0] ?? null, 'the quota id'));
    }
}

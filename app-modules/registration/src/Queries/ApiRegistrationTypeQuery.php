<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\RequiresStringArgument;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\RegistrationType;

/**
 * The registration type a token-API write names (update, delete; addendum
 * §2.3), behind those routes' capability `manage-registration-types`.
 * Argument `[0]`: the type ULID (the controller checks the shape first).
 * `BrandScope` narrows to the token's brand, so another brand's type is a
 * 404.
 *
 * @implements Query<RegistrationType>
 */
final class ApiRegistrationTypeQuery implements Query
{
    use RequiresStringArgument;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRegistrationTypes;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return RegistrationType::query()->whereKey($this->stringArgument($arguments[0] ?? null, 'the registration type id'));
    }
}

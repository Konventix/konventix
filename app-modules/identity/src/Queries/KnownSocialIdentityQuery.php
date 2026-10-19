<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * Is this provider identity linked to an account? The social callback asks
 * it for a guest about to log in, dispatched as `identity:social-sign-in`
 * (step-5 R53); the caller eager-loads `user`. Arguments: provider key,
 * provider user id.
 *
 * @implements Query<SocialIdentity>
 */
final class KnownSocialIdentityQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return SocialIdentity::query()
            ->where('provider', (string) ($arguments[0] ?? ''))
            ->where('provider_user_id', (string) ($arguments[1] ?? ''));
    }
}

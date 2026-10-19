<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Models\Passkey;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's passkeys (step-5 R52): the finder of the passkey
 * removal, so a stranger's passkey id answers 404, as the controller did.
 *
 * @implements Query<Passkey>
 */
final class MyPasskeysQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Passkey::query()->where('user_id', $actor->id);
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Models\Consent;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's consents on the brand the request resolved (step-5
 * R52): the privacy page's list and the withdrawal's finder, so a stranger's
 * consent id answers 404.
 *
 * @implements Query<Consent>
 */
final class MyConsentsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Consent::query()->where('subject_id', $actor->id);
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's own stored channel choices (the preferences page
 * derives its toggles from them). A participant Query: `Capability::
 * Authenticated`, and the row rule is the builder — only rows whose
 * `recipient_id` is the actor. An actor that is not a person owns none.
 *
 * @implements Query<NotificationPreference>
 */
final class NotificationPreferencesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return NotificationPreference::query()->whereKey([]);
        }

        return NotificationPreference::query()->where('recipient_id', $actor->id);
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The record a resend starts from, found with the resend capability instead
 * of the viewing one: resending was always checked before the record was
 * looked up, so a person holding `ResendMessage` without `ViewMessageLog`
 * keeps being able to. Same rows and argument as `MessageQuery`.
 *
 * @implements Query<MessageRecord>
 */
final class MessageToResendQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ResendMessage;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(MessageQuery::class)->for($actor, ...$arguments);
    }
}

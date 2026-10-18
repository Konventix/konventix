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
 * One delivery-log record by id (argument `[0]`: the message ULID from the
 * URL), or — with no argument — the log the detail page's resend list is cut
 * from (`->where('resent_from_id', …)`). The rows are `MessageLogQuery`'s, so
 * a message of a brand outside the console scope is simply absent and the
 * page answers 404.
 *
 * @implements Query<MessageRecord>
 */
final class MessageQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewMessageLog;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $rows = app(MessageLogQuery::class)->for($actor);

        $id = $arguments[0] ?? null;

        return is_string($id) ? $rows->whereKey($id) : $rows;
    }
}

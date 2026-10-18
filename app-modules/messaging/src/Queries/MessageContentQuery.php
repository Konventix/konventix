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
 * Reading what a message said — the rendered subject and body and the payload
 * they came from, which usually carry personal data (SPEC "Capabilities").
 * Seeing that a message was sent is `MessageLogQuery`; this Query exists so
 * the detail page asks `canQuery(MessageContentQuery::class)` for the one
 * flag that decides what `MessageLogDetailData` reveals. Its rows are the
 * log's, narrowed the same way.
 *
 * @implements Query<MessageRecord>
 */
final class MessageContentQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewMessageContent;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(MessageQuery::class)->for($actor, ...$arguments);
    }
}

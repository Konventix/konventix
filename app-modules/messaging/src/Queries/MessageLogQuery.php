<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The delivery log of the brands of the console scope (ADR-0048 decision 6):
 * the list, and the distinct template keys its filter offers. The caller adds
 * the selection and the request filters on top, so a brand outside the scope
 * can never be reached by naming it. Escapes `BrandScope` (ADR-0029); with no
 * resolved scope the log is empty.
 *
 * @implements Query<MessageRecord>
 */
final class MessageLogQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewMessageLog;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return MessageRecord::withoutBrandScope()
            ->whereIn('brand_id', app(ConsoleScope::class)->brandIds());
    }
}

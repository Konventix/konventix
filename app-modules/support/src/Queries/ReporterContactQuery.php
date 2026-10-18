<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Scope\VisibleRequests;

/**
 * Who may read a reporter's unmasked contact (`support.view-reporter-contact`,
 * design §10.8). The detail page asks `canQuery()` of this class before it
 * shows the address or account id; the disclosure audit stays with the page.
 * Argument `[0]` is the request id; the rows are the ones the actor may see.
 *
 * @implements Query<SupportRequest>
 */
final class ReporterContactQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewReporterContact;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $id = $arguments[0] ?? null;

        $query = VisibleRequests::narrow(SupportRequest::query(), $actor);

        return is_string($id) ? $query->whereKey($id) : $query->whereRaw('1 = 0');
    }
}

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
 * The finder behind the console's five writes. It carries the writes' own
 * capability (`support.triage-requests`) rather than `ViewRequests`, so a
 * person without triage is refused (403) before any row is read — where
 * `Gate::authorize(TriageRequests)` stood before the row was looked up — and
 * a request outside the scope is a 404. Argument `[0]` is the request id.
 *
 * @implements Query<SupportRequest>
 */
final class SupportRequestToTriageQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::TriageRequests;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $id = $arguments[0] ?? null;

        $query = VisibleRequests::narrow(SupportRequest::query(), $actor);

        return is_string($id) ? $query->whereKey($id) : $query->whereRaw('1 = 0');
    }
}

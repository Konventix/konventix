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
 * One request of the console's detail page: the row the actor may see
 * ({@see VisibleRequests}) with its whole thread — internal notes included,
 * oldest first — and its escalation rows in stage order already loaded.
 * Argument `[0]` is the request id; a request outside the scope is simply
 * absent, so the controller's `firstOrFail()` answers 404.
 *
 * @implements Query<SupportRequest>
 */
final class SupportRequestQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewRequests;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $id = $arguments[0] ?? null;

        $query = VisibleRequests::narrow(SupportRequest::query(), $actor);

        return (is_string($id) ? $query->whereKey($id) : $query->whereRaw('1 = 0'))
            ->with([
                'messages' => fn ($messages) => $messages->orderBy('created_at'),
                'escalations' => fn ($escalations) => $escalations->orderBy('stage_position'),
            ]);
    }
}

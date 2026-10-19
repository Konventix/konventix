<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceEventWindow;

/**
 * The finder of `POST /events/{event}/resource-types` (§5 #3): the event
 * window of the token's own brand, behind the write route's capability
 * (`manage-resource-types`) — a token that may create categories needs no
 * read capability to do so. Argument `[0]`: the event ULID. Brand scope comes
 * from the ambient API brand.
 *
 * @implements Query<ResourceEventWindow>
 */
final class ApiTypeEventWindowQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageResourceTypes;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return ResourceEventWindow::query()->where('event_id', (string) ($arguments[0] ?? ''));
    }
}

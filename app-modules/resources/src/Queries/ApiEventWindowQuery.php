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
 * The finder of `GET /events/{event}/resource-types` (§5 #3): the event
 * window of the token's own brand, behind the route's capability
 * (`view-resources`). A token without it gets 403 whether or not the event
 * exists. Argument `[0]`: the event ULID. Brand scope comes from the ambient
 * API brand (`ResolveApiBrand`).
 *
 * @implements Query<ResourceEventWindow>
 */
final class ApiEventWindowQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return ResourceEventWindow::query()->where('event_id', (string) ($arguments[0] ?? ''));
    }
}

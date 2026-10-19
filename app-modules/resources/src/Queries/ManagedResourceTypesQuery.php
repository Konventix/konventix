<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceType;

/**
 * The upsert probe of `POST /events/{event}/resource-types`: the categories
 * of one event (argument `[0]`: the event ULID) of the token's own brand,
 * behind the write route's capability (`manage-resource-types`). The token API
 * creates or updates by slug; `ResourceTypesQuery` (`view-resources`) stays
 * the list. Brand scope comes from the ambient API brand.
 *
 * @implements Query<ResourceType>
 */
final class ManagedResourceTypesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageResourceTypes;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return ResourceType::query()->where('event_id', (string) ($arguments[0] ?? ''));
    }
}

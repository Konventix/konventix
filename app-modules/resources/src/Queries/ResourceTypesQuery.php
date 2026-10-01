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
 * The categories of one event (first argument: the event id), in display
 * order. Brand scope comes from the ambient brand.
 *
 * @implements Query<ResourceType>
 */
final class ResourceTypesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return ResourceType::query()
            ->where('event_id', (string) $arguments[0])
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}

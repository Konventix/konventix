<?php

declare(strict_types=1);

namespace Konventix\Event\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Concerns\NarrowsToConsoleScope;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * The event behind an edit page (addendum §3.2, R19), behind
 * `event.update-event`, so a page that answers 403 today keeps answering
 * 403: the edit form and the hub editor read through it.
 *
 * Arguments: `[0]` brand ULIDs (an empty list is the whole console scope),
 * `[1]` the relations the page needs, out of `days`, `venues`,
 * `brandVenues` (the venues of the event's own brand, the assignable
 * ones), `hubLayout` and `lanDetails` (#757); unknown names are ignored. Every relation is
 * loaded with `BrandScope` removed: the admin host hardens the scope to zero
 * rows, and a relation re-applies it on the related model
 * (.ai/rules/app-modules-src.md).
 *
 * @implements Query<Event>
 */
final class EditableEventQuery implements Query
{
    use NarrowsToConsoleScope;

    private const array RELATIONS = ['days', 'venues', 'brandVenues', 'hubLayout', 'lanDetails'];

    public static function capability(): BackedEnum
    {
        return Permission::UpdateEvent;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $requested = is_array($arguments[1] ?? null) ? $arguments[1] : [];
        $brands = $this->brandsToRead($actor, $brandIds);

        $eager = [];

        foreach (array_values(array_intersect(self::RELATIONS, $requested)) as $relation) {
            $eager[$relation] = $relation === 'brandVenues'
                ? fn ($query) => $query->withoutGlobalScope(BrandScope::class)->select(['venues.id', 'venues.name', 'venues.city', 'venues.brand_id'])
                : fn ($query) => $query->withoutGlobalScope(BrandScope::class);
        }

        return Event::withoutBrandScope()
            ->when($brands !== null, fn (Builder $query) => $query->whereIn((new Event)->qualifyColumn('brand_id'), $brands))
            ->with($eager);
    }
}

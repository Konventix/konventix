<?php

declare(strict_types=1);

namespace Konventix\Gallery\Search;

use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Galleries in the console search (#677): the name, read through the same
 * `GalleriesQuery` as the galleries list (`gallery.manage-galleries`). That one
 * capability opens the list and the edit page alike, so a hit links to the edit
 * page. A hit shows the list's name, brand, state and image count; images and
 * their captions are not searched. A gallery that belongs to an event is found
 * only with that event picked, one that belongs to none is always found.
 */
final class GallerySearchSource implements SearchSource
{
    public function module(): string
    {
        return 'gallery';
    }

    public function type(): string
    {
        return 'gallery';
    }

    public function query(): string
    {
        return GalleriesQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Gallery)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(GalleriesQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name"],
        )
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            // One grouped count for the page, as the list does: `withCount` on
            // the images would re-apply BrandScope on the admin host.
            ->withCount(['images' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Galleries');

        $results = [];

        foreach ($rows as $gallery) {
            $images = (int) $gallery->getAttribute('images_count');
            $brand = count($brands) > 1 ? ($brands[$gallery->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $gallery->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $gallery->name,
                url: route('admin.galleries.edit', $gallery->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([$gallery->visibility->label(), trans_choice(':count image|:count images', $images), $brand])),
                badge: $gallery->state === GalleryState::Published ? __('Published') : __('Draft'),
                badgeState: $gallery->state === GalleryState::Published ? SearchResult::STATE_OK : null,
                exact: $gallery->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}

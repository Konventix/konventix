<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Queries\MediaItemsQuery;

/**
 * Library files in the console search (#677): the file name, read through the
 * same `MediaItemsQuery` as the media library (`platform.view-media`), so only
 * library files appear, never protected or gallery images (ADR-0035, ADR-0077).
 * A hit shows what the library list shows without a picture: the name, the
 * type and the brand. No storage path or URL is ever part of a row.
 *
 * The library has no detail page, so a hit opens the library with the file
 * name already searched, narrowed to the file's brand: the list defaults its
 * brand filter from the console selection, and a search from elsewhere would
 * otherwise land on a list that hides the file.
 */
final class MediaSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'platform';
    }

    public function type(): string
    {
        return 'media';
    }

    public function query(): string
    {
        return MediaItemsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new MediaItem)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(MediaItemsQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.original_filename"],
        )
            ->select(["{$table}.id", "{$table}.brand_id", "{$table}.original_filename", "{$table}.mime_type"])
            ->orderBy("{$table}.original_filename")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Media');

        $results = [];

        foreach ($rows as $item) {
            $brand = count($brands) > 1 ? ($brands[$item->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $item->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $item->original_filename,
                url: route('admin.media.index', ['search' => $item->original_filename, 'brand' => $item->brand_id], absolute: false),
                subtitle: $brand === null ? $item->mime_type : "{$item->mime_type} · {$brand}",
                exact: $item->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}

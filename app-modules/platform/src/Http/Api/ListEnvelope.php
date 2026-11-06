<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Api;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;

/**
 * The shared list envelope of every /v1 collection endpoint:
 * `{data, meta: {count}, links: {next}}`, cursor-paginated.
 *
 * The next link keeps the request's query string. A cursor paginator drops it
 * by default, so page two of a filtered list answered unfiltered rows, lost its
 * `limit`, and answered 422 on a list that requires `source`.
 */
final class ListEnvelope
{
    /**
     * @param  CursorPaginator<int, mixed>  $page
     * @param  callable(mixed): mixed  $map
     */
    public static function from(CursorPaginator $page, callable $map): JsonResponse
    {
        $items = array_map($map, $page->items());

        return response()->json([
            'data' => $items,
            'meta' => ['count' => count($items)],
            'links' => ['next' => $page->withQueryString()->nextPageUrl()],
        ]);
    }

    /**
     * The same envelope for a list whose order cannot be keyed by a cursor (a
     * computed sort such as the attendee list's natural seat order): page
     * numbers instead, `links.next` is the URL of the next page or null.
     *
     * @param  Paginator<int, mixed>  $page  from `simplePaginate()`
     * @param  callable(mixed): mixed  $map
     */
    public static function fromPage(Paginator $page, callable $map): JsonResponse
    {
        $items = array_map($map, $page->items());

        return response()->json([
            'data' => $items,
            'meta' => ['count' => count($items)],
            'links' => ['next' => $page->withQueryString()->nextPageUrl()],
        ]);
    }
}

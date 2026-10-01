<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Api;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Http\JsonResponse;

/**
 * The shared list envelope of every /v1 collection endpoint:
 * `{data, meta: {count}, links: {next}}`, cursor-paginated.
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
            'links' => ['next' => $page->nextPageUrl()],
        ]);
    }
}

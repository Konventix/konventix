<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\Event\Models\Event;
use Konventix\Event\Queries\EventsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * Finding the event of a `/v1` path: a ULID or `slug:<x>` (as `RouteKey`),
 * through a Query, so a token without the read capability is a 403 and another
 * brand's row, or a malformed key, a 404. The brand is the path's, fixed by
 * `ResolveApiBrand`.
 */
trait ResolvesApiEvents
{
    private function brandId(Request $request): string
    {
        return (string) $request->attributes->get('brand')->getKey();
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel
     */
    private function byKey(Builder $query, string $key): mixed
    {
        return match (true) {
            Str::isUlid($key) => $query->whereKey($key)->firstOrFail(),
            str_starts_with($key, 'slug:') && strlen($key) > 5 => $query->where('slug', substr($key, 5))->firstOrFail(),
            default => abort(404),
        };
    }

    private function event(ActionDispatcher $dispatcher, string $key): Event
    {
        return $this->byKey($dispatcher->query(EventsQuery::class), $key);
    }
}

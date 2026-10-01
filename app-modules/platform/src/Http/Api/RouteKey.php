<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Api;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Resolves the id-or-slug path parameter of a /v1 route: a ULID is the key,
 * `slug:<x>` the slug, anything else is a 404. The model's own global scopes
 * (BrandScope inside the request's brand context) still apply, so another
 * brand's row is never found.
 */
final class RouteKey
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel
     */
    public static function resolve(string $modelClass, string $value): Model
    {
        $query = $modelClass::query();

        $model = match (true) {
            Str::isUlid($value) => $query->whereKey($value)->first(),
            str_starts_with($value, 'slug:') && strlen($value) > 5 => $query->where('slug', substr($value, 5))->first(),
            default => null,
        };

        if ($model instanceof $modelClass) {
            return $model;
        }

        abort(404);
    }
}

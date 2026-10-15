<?php

declare(strict_types=1);

namespace Konventix\Faq\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A search term for an `ILIKE '%…%'`: cleaned, capped, and with the LIKE
 * wildcards escaped, so `%` and `_` in a question are literal.
 */
final class LikeTerm
{
    public const int MAX_LENGTH = 100;

    public static function clean(string $raw): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', $raw)), self::MAX_LENGTH, '');
    }

    /** Postgres' default LIKE escape is the backslash (AttendeeListQuery::escapeLike, copied on purpose: ADR-0004). */
    public static function escape(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  list<string>  $columns
     * @return Builder<covariant Model>
     */
    public static function contains(Builder $query, string $term, array $columns): Builder
    {
        $pattern = '%'.self::escape($term).'%';

        return $query->where(function (Builder $inner) use ($pattern, $columns): void {
            foreach ($columns as $column) {
                $inner->orWhere($column, 'ilike', $pattern);
            }
        });
    }
}

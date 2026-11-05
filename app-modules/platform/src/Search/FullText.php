<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Illuminate\Database\Eloquent\Builder;

/**
 * Full-text matching over long text (#677, D-SRC-05): the `simple` configuration
 * (no stemming, so German and English share one index) over text folded by
 * `public.konventix_unaccent()`.
 *
 * The vector is a GIN **expression index** on the table, not a stored
 * generated column: nothing is rewritten, the model and its exports stay as
 * they are, and a column added to a search later is one more index, not a
 * schema change on the table. The index and the query must spell the vector
 * the same way; `vector()` is that spelling, and the migrations repeat its
 * output literally.
 *
 * The term never reaches `to_tsquery` syntax raw. Everything but the last word
 * goes through `websearch_to_tsquery`, which accepts any text (quotes, `-`,
 * `or`, `&`, `(` are its own gentle syntax and never an error). The last word
 * may still be half typed in the palette, so it is cut down to letters and
 * digits in PHP and again in SQL, and only then gets `:*` for prefix matching.
 */
final class FullText
{
    /** A tsvector may not exceed 1 MB: cap the text so an insert can never fail on a very long body. */
    public const int MAX_CHARACTERS = 100000;

    /**
     * The tsvector SQL for these columns, in this order.
     *
     * @param  Builder<*>  $query
     * @param  list<string>  $columns
     */
    public static function vector(Builder $query, array $columns): string
    {
        $grammar = $query->getQuery()->getGrammar();
        $parts = array_map(static fn (string $column): string => "coalesce({$grammar->wrap($column)}, '')", $columns);

        return "to_tsvector('simple', public.konventix_unaccent(left(".implode(" || ' ' || ", $parts).', '.self::MAX_CHARACTERS.')))';
    }

    /**
     * Full text reads words. A term with other characters in it (`%`, `_`, `@`,
     * `.`, a hyphen inside a word, an operator character) is meant literally
     * and only the plain "contains" looks at it, as on the list pages; "100%"
     * must not find "100". Quotes (a phrase) and a hyphen that starts a word
     * (leaving it out) are the two bits of websearch syntax kept.
     */
    public static function isWordsOnly(string $term): bool
    {
        $words = (string) preg_replace('/(?<![\p{L}\p{N}])-(?=[\p{L}\p{N}])|"/u', '', $term);

        return preg_match('/^[\p{L}\p{N}\s]*[\p{L}\p{N}][\p{L}\p{N}\s]*$/u', $words) === 1;
    }

    /**
     * @param  Builder<*>  $query
     * @param  list<string>  $columns
     * @return array{0: string|null, 1: list<string>} the predicate and its bindings; null SQL when the term has no word to look for
     */
    public static function matches(Builder $query, array $columns, string $term): array
    {
        $last = null;
        $head = $term;

        // A half-typed last word is a prefix, unless it follows a `-`, an open
        // quote or `or`, where websearch syntax gives it another meaning.
        if (preg_match('/^(.*?)([\p{L}\p{N}]+)$/us', $term, $m) === 1
            && preg_match('/(?:-|"|(?:^|\s)or\s*)$/iu', $m[1]) !== 1) {
            [$head, $last] = [$m[1], $m[2]];
        }

        if (! self::isWordsOnly($term)) {
            return [null, []];
        }

        $vector = self::vector($query, $columns);

        if ($last === null) {
            return ["{$vector} @@ websearch_to_tsquery('simple', public.konventix_unaccent(?))", [$term]];
        }

        return [
            "{$vector} @@ (websearch_to_tsquery('simple', public.konventix_unaccent(?)) && coalesce(to_tsquery('simple', "
            ."nullif(regexp_replace(public.konventix_unaccent(?), '[^[:alnum:]]+', '', 'g'), '') || ':*'), ''::tsquery))",
            [$head, $last],
        ];
    }
}

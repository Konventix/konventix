<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A search term for an `ILIKE '%…%'`: cleaned, capped, and with the LIKE
 * wildcards escaped, so `%` and `_` in a question are literal. Shared by every
 * console search source (#677, ADR-0099); it began in FAQ.
 *
 * It is also where a source gets the other two layers of D-SRC-05 with little
 * change: every "contains" compares through `public.konventix_unaccent()` on
 * both sides ("muller" finds "Müller", "weiss" finds "Weiß"), which a GIN
 * trigram index on the same expression serves; `fullText:` columns add a
 * whole-word match over long text (`FullText`); and in the fuzzy pass
 * (`SearchPass`, run by the registry only when the plain pass found nothing)
 * name-like columns also match values that are merely similar. The columns
 * that go fuzzy are the ones named in `FUZZY_COLUMNS`, never an id, slug,
 * number, code or e-mail address: a near-miss order number must not look
 * like a match. `rank()` puts exact before prefix before contains before
 * fuzzy, within the source's group.
 */
final class LikeTerm
{
    public const int MAX_LENGTH = 100;

    /** Terms shorter than this are ranked on the plain column, see `rank()`. */
    public const int CHEAP_RANK_BELOW = 3;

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
     * Column names (after the table and any JSON path) that may match by
     * similarity: people's and things' names. Compared lower-cased.
     */
    public const array FUZZY_COLUMNS = [
        'name', 'title', 'display_name', 'organization_name', 'billing_recipient_name',
        'recipientname', 'organizationname', 'speaker',
    ];

    /**
     * Whether the term could be part of a ULID: Crockford's alphabet has no
     * `i`, `l`, `o` or `u`. A search for a name or a word almost always has one,
     * and then a "contains" on an id column cannot match anything; leaving it
     * out of the query lets the other columns use their indexes. Exact, not a
     * heuristic.
     */
    public static function couldBeKeyFragment(string $term): bool
    {
        return preg_match('/^[0-9a-hjkmnp-tv-z]+$/i', $term) === 1;
    }

    /** Columns holding paragraphs: matched, never ranked on. */
    public const array LONG_TEXT_COLUMNS = ['message', 'body', 'teaser', 'description', 'rules', 'answer'];

    /**
     * The match alone: accent-insensitive "contains" on each column, the
     * fuzzy and full-text clauses when asked for, and no ordering. A page that
     * has its own order (the public help page's `position`) calls this and
     * keeps it; ranking is something a search source asks for (`rank()`, or
     * `containsOrKey()` which does), never a side effect of matching.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns
     * @param  list<string>|null  $fuzzy  columns that may match by similarity; null: those of `$columns` named in `FUZZY_COLUMNS`
     * @param  list<string>  $fullText  long-text columns, matched by whole words (and the last word by prefix)
     * @return Builder<TModel>
     */
    public static function contains(Builder $query, string $term, array $columns, ?array $fuzzy = null, array $fullText = []): Builder
    {
        return $query->where(function (Builder $inner) use ($term, $columns, $fuzzy, $fullText): void {
            self::addMatches($inner, $term, $columns, $fuzzy, $fullText);
        });
    }

    /**
     * The search sources' entry point: like `contains()`, and a row whose
     * primary key is the term matches too (a ULID typed or pasted from a URL),
     * the "exact id" hit of the search; the best matches come first (`rank()`).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns
     * @param  list<string>|null  $fuzzy
     * @param  list<string>  $fullText
     * @return Builder<TModel>
     */
    public static function containsOrKey(Builder $query, string $term, array $columns, ?array $fuzzy = null, array $fullText = []): Builder
    {
        $query->where(function (Builder $inner) use ($term, $columns, $fuzzy, $fullText): void {
            self::addMatches($inner, $term, $columns, $fuzzy, $fullText);

            if (Str::isUlid($term)) {
                $inner->orWhereKey(Str::lower($term));
            }
        });

        return self::rank($query, $term, $columns, $fuzzy);
    }

    /**
     * The OR-ed match clauses, for a source that builds its own `where` group
     * (several column sets, a subquery) and calls `rank()` itself.
     *
     * @param  Builder<*>  $inner
     * @param  list<string|Expression>  $columns
     * @param  list<string>|null  $fuzzy
     * @param  list<string>  $fullText
     */
    public static function addMatches(Builder $inner, string $term, array $columns, ?array $fuzzy = null, array $fullText = []): void
    {
        $pattern = '%'.self::escape($term).'%';

        foreach (self::withoutImpossibleKeys($columns, $term) as $column) {
            self::orWhereSql($inner, self::fold($inner, $column).' ilike public.konventix_unaccent(?)', [$pattern]);
        }

        $similar = self::fuzzyColumns($columns, $fuzzy);

        if ($similar !== []) {
            SearchPass::noteFuzzyColumns();
        }

        if (SearchPass::isFuzzy()) {
            foreach ($similar as $column) {
                // `<%` is served by a GIN trigram index; the threshold is the
                // session's `pg_trgm.word_similarity_threshold`, set per
                // source by the registry with SET LOCAL (PgBouncer-safe).
                self::orWhereSql($inner, 'public.konventix_unaccent(?) <% '.self::fold($inner, $column), [$term]);
            }
        }

        if ($fullText !== []) {
            [$sql, $bindings] = FullText::matches($inner, $fullText, $term);

            if ($sql !== null) {
                self::orWhereSql($inner, $sql, $bindings);
            }
        }
    }

    /**
     * Orders the best matches first: the term is the whole value (0), starts
     * it (1), is somewhere in it (2), or the row matched only by similarity
     * or by a long text (3). In the fuzzy pass, closer values come first
     * within the last tier. The source's own `orderBy` follows as the
     * tiebreaker, so this must run before it: `containsOrKey()` does.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string|Expression>  $columns  an `Expression` ranks by a computed value, e.g. a subselect
     * @param  list<string>|null  $fuzzy
     * @return Builder<TModel>
     */
    public static function rank(Builder $query, string $term, array $columns, ?array $fuzzy = null): Builder
    {
        // A long text contains the term in every row it matched: no ranking signal.
        $columns = array_values(array_filter(
            self::withoutImpossibleKeys($columns, $term),
            static fn (string|Expression $column): bool => $column instanceof Expression
                || ! in_array(Str::lower((string) preg_replace('/^.*(?:\.|->>?)/', '', $column)), self::LONG_TEXT_COLUMNS, true),
        ));

        if ($columns === []) {
            return $query;
        }

        $escaped = self::escape($term);
        $short = mb_strlen($term) < self::CHEAP_RANK_BELOW;

        // The CASE is evaluated for every matching row before LIMIT, and a
        // two-character term matches most rows of a large table: with
        // `unaccent()` three times per column that was the whole cost of the
        // search (D-SRC-03: the palette must answer in about a second). A
        // short term is ranked on the plain column instead: exact, then
        // starts-with, no accent folding (the match itself still folds), and
        // "contains" is the remaining tier.
        $tiers = $short
            ? [
                [0, 'lower(%s) = lower(?)', $term],
                [1, '%s ilike ?', $escaped.'%'],
            ]
            : [
                [0, 'lower(%s) = lower(public.konventix_unaccent(?))', $term],
                [1, '%s ilike public.konventix_unaccent(?)', $escaped.'%'],
                [2, '%s ilike public.konventix_unaccent(?)', '%'.$escaped.'%'],
            ];

        $sql = 'case';
        $bindings = [];

        foreach ($tiers as [$tier, $template, $value]) {
            $tests = [];

            foreach ($columns as $column) {
                $tests[] = sprintf($template, $short ? $query->getQuery()->getGrammar()->wrap($column) : self::fold($query, $column));
                $bindings[] = $value;
            }

            $sql .= ' when ('.implode(' or ', $tests).") then {$tier}";
        }

        self::orderBySql($query, $sql.($short ? ' else 2 end' : ' else 3 end'), $bindings);

        $similar = self::fuzzyColumns($columns, $fuzzy);

        if (SearchPass::isFuzzy() && $similar !== []) {
            $scores = [];
            $scoreBindings = [];

            foreach ($similar as $column) {
                $scores[] = 'coalesce(word_similarity(public.konventix_unaccent(?), '.self::fold($query, $column).'), 0)';
                $scoreBindings[] = $term;
            }

            self::orderBySql($query, 'greatest('.implode(', ', $scores).')', $scoreBindings, descending: true);
        }

        return $query;
    }

    /**
     * Drops the id columns (`id`, `…_id`) a term cannot be part of, see
     * `couldBeKeyFragment()`.
     *
     * @param  list<string|Expression>  $columns
     * @return list<string|Expression>
     */
    private static function withoutImpossibleKeys(array $columns, string $term): array
    {
        if (self::couldBeKeyFragment($term)) {
            return $columns;
        }

        return array_values(array_filter($columns, static fn (string|Expression $column): bool => $column instanceof Expression
            || preg_match('/(?:^|[.>])(?:\w+_)?id$/', $column) !== 1));
    }

    /**
     * The SQL built here is the grammar's own quoted identifiers around fixed
     * text, and every user-typed value is a binding; `Expression` says so to
     * the query builder, which types its raw methods as literal strings.
     *
     * @param  Builder<*>  $query
     * @param  list<string>  $bindings
     */
    private static function orWhereSql(Builder $query, string $sql, array $bindings): void
    {
        $query->getQuery()->whereRaw(new SearchSql($sql), $bindings, 'or');
    }

    /**
     * An ORDER BY expression with bindings. `orderBy()` takes the expression as
     * the column; its bindings are added by hand, in call order.
     *
     * @param  Builder<*>  $query
     * @param  list<string>  $bindings
     */
    private static function orderBySql(Builder $query, string $sql, array $bindings, bool $descending = false): void
    {
        $base = $query->getQuery();
        $base->orderBy(new SearchSql($sql), $descending ? 'desc' : 'asc');
        $base->addBinding($bindings, 'order');
    }

    /**
     * `public.konventix_unaccent(<column>)`, the expression the GIN trigram
     * indexes are built on. A JSON path (`orders.billing_party->recipientName`)
     * is wrapped by the grammar into its `->>` text form.
     *
     * @param  Builder<*>  $query
     */
    public static function fold(Builder $query, string|Expression $column): string
    {
        return 'public.konventix_unaccent('.$query->getQuery()->getGrammar()->wrap($column).')';
    }

    /**
     * @param  list<string|Expression>  $columns
     * @param  list<string>|null  $fuzzy
     * @return list<string>
     */
    public static function fuzzyColumns(array $columns, ?array $fuzzy): array
    {
        if ($fuzzy !== null) {
            return $fuzzy;
        }

        $similar = [];

        foreach ($columns as $column) {
            if (! is_string($column)) {
                continue;
            }

            $short = Str::lower((string) preg_replace('/^.*(?:\.|->>?)/', '', $column));

            if (in_array($short, self::FUZZY_COLUMNS, true)) {
                $similar[] = $column;
            }
        }

        return $similar;
    }
}

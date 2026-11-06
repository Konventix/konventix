<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Closure;

/**
 * Which pass of a search a source is running (#677, D-SRC-05).
 *
 * Every source first runs plain: accent-insensitive "contains" and full text.
 * When that finds too little, the registry runs it a second time with the
 * fuzzy pass on, and `LikeTerm` adds similar-value clauses on the short
 * name-like columns. The source's code is the same in both passes, which is
 * why the pass is ambient state and not one more argument on every call: the
 * registry sets it around one synchronous `results()` call and always puts it
 * back, so nothing leaks into the next source or request.
 *
 * `LikeTerm` reports through `noteFuzzyColumns()` when a source has columns
 * a second pass could use. A source that has none (ids, slugs, e-mail) is not
 * asked twice.
 */
final class SearchPass
{
    private static bool $fuzzy = false;

    private static bool $fuzzyColumns = false;

    public static function isFuzzy(): bool
    {
        return self::$fuzzy;
    }

    public static function noteFuzzyColumns(): void
    {
        self::$fuzzyColumns = true;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $run
     * @return array{0: T, 1: bool} the result and whether a fuzzy pass could add anything
     */
    public static function run(bool $fuzzy, Closure $run): array
    {
        $before = [self::$fuzzy, self::$fuzzyColumns];
        self::$fuzzy = $fuzzy;
        self::$fuzzyColumns = false;

        try {
            $result = $run();

            return [$result, self::$fuzzyColumns];
        } finally {
            [self::$fuzzy, self::$fuzzyColumns] = $before;
        }
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * What the error log hears when a search source fails (D-SRC-07: "Never the
 * term").
 *
 * The original exception cannot be reported. A `QueryException`'s message is the
 * SQL with the bindings substituted, so a statement timeout, which is the
 * designed failure path, would write the typed name or address into the log and
 * into Sentry; any other exception may carry the term in its message just as
 * well. So this is a new exception with fixed wording: the source's type, the
 * class of what failed, the SQLSTATE and the SQL with its `?` placeholders. No
 * bindings, no original message, no previous exception (the chain is printed
 * too), and no argument values in the stack trace (a frame such as
 * `ConsoleSearch::run()` holds the raw term).
 */
final class SearchSourceFailure extends RuntimeException
{
    public static function of(string $type, Throwable $failure, string $term): self
    {
        // Frames capture their arguments when the exception is built; whether
        // they do is a php.ini choice (off in production images), not ours.
        $ignore = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '1');

        try {
            $sqlState = $failure instanceof QueryException ? ($failure->errorInfo[0] ?? null) : null;
            $sql = $failure instanceof QueryException ? $failure->getSql() : null;

            return new self(trim(sprintf(
                'Search source "%s" failed: %s%s%s',
                $type,
                $failure::class,
                is_string($sqlState) ? " (SQLSTATE {$sqlState})" : '',
                // A source that inlined the term into its SQL must not print it.
                $sql !== null ? ' [SQL: '.str_ireplace($term, '?', $sql).']' : '',
            )));
        } finally {
            ini_set('zend.exception_ignore_args', $ignore === false ? '' : $ignore);
        }
    }
}

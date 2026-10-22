<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use ErrorException;

/**
 * Creates the `public/storage` link once, however many callers race for it.
 *
 * `konventix:seed` links public storage so seeded media resolves, and under
 * `test --parallel` several workers seed at the same moment against the one
 * `public/` directory they share. Checking first and then calling
 * `storage:link` lost that race: both workers saw no link, the second
 * `symlink()` failed with "File exists" and the seed test went red on an
 * unchanged tree (pipelines 3372, 3378). A dangling link — its target not
 * created yet — is not `file_exists()` either, and blocked `symlink()` the
 * same way.
 */
final class PublicStorageLink
{
    /**
     * @param  Closure(): mixed  $create  makes the link, e.g. by calling `storage:link`
     */
    public static function ensure(string $link, Closure $create): void
    {
        if (self::exists($link)) {
            return;
        }

        try {
            $create();
        } catch (ErrorException $exception) {
            // Another caller linked it between the check and the call.
            if (! self::exists($link)) {
                throw $exception;
            }
        }
    }

    /**
     * A dangling link counts: it blocks `symlink()` although `file_exists()`
     * says no. The stat cache is cleared because the answer changes under us.
     *
     * @phpstan-impure the filesystem is the state; a second call can answer differently
     */
    private static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return is_link($path) || file_exists($path);
    }
}

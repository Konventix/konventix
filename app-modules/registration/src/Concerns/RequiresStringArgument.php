<?php

declare(strict_types=1);

namespace Konventix\Registration\Concerns;

use InvalidArgumentException;

/**
 * The key a token-API Query is asked for is a route parameter, always a
 * string. Anything else is a caller bug and fails loudly as one; it must not
 * be read as the empty key, which would answer 404 and hide the bug.
 */
trait RequiresStringArgument
{
    private function stringArgument(mixed $value, string $name): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException(sprintf('%s needs %s as a string, got %s.', static::class, $name, get_debug_type($value)));
        }

        return $value;
    }
}

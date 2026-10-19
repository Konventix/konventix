<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

/**
 * `authorize()` receives exactly the arguments `handle()` will receive
 * (`AuthorizesRows`), positional or — when a caller dispatched with named
 * arguments — keyed by parameter name. Every Competition row rule reads its
 * arguments through here, so both spellings work.
 */
trait ReadsArguments
{
    /**
     * @param  array<int|string, mixed>  $arguments
     */
    private function argument(array $arguments, int $position, string $name): mixed
    {
        return array_key_exists($name, $arguments) ? $arguments[$name] : ($arguments[$position] ?? null);
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Platform\Imports;

/**
 * "This request imports history" (spec §4.4). Bound `scoped`: an import
 * request never leaves the next request in import mode. Messaging refuses to
 * queue anything while it is active.
 */
final class ImportContext
{
    private int $depth = 0;

    public function active(): bool
    {
        return $this->depth > 0;
    }

    public function activate(): void
    {
        $this->depth = max($this->depth, 1);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(callable $callback): mixed
    {
        $this->depth++;

        try {
            return $callback();
        } finally {
            $this->depth--;
        }
    }
}

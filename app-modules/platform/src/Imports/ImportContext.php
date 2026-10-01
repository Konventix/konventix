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
     * Wrap the transaction whose after-commit work you want covered; never
     * call this inside an open transaction. The context ends when the
     * callback returns, which is before an enclosing transaction commits and
     * fires its `DB::afterCommit` callbacks (they would then see it inactive).
     *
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

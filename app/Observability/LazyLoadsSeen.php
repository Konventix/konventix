<?php

declare(strict_types=1);

namespace App\Observability;

/**
 * The `model.relation` pairs this request or job already logged as a lazy
 * load (`QueryLogging`). Bound `scoped`, so Octane and the queue worker start
 * every request and job with an empty set: an N+1 over fifty rows is one
 * line, not fifty.
 */
final class LazyLoadsSeen
{
    /** @var array<string, true> */
    private array $seen = [];

    /**
     * True the first time a key is seen in this scope, false after.
     */
    public function first(string $key): bool
    {
        if (isset($this->seen[$key])) {
            return false;
        }

        $this->seen[$key] = true;

        return true;
    }
}

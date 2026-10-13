<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Closure;

/**
 * Remembers a value for the rest of the request (or queued job) that asked
 * for it, under a key the caller names, and can drop it again on a write.
 *
 * Bound scoped (PlatformServiceProvider): Octane forgets scoped instances
 * after every operation, so nothing here outlives a request. It holds live
 * state only: the cross-request cache is `BrandCache`. Laravel's `once()` is
 * flushed by Octane too (`FlushOnce`), but it is keyed by call site, cannot be
 * forgotten after a write and survives between the requests of one test, so
 * code that must see its own writes uses this instead.
 *
 * `null` is a value here: a lookup that found nothing is not repeated. A
 * callback that throws leaves nothing behind.
 */
final class RequestMemo
{
    /** @var array<string, mixed> */
    private array $values = [];

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public function remember(string $key, Closure $callback): mixed
    {
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }

        return $this->values[$key] = $callback();
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function forget(string $key): void
    {
        unset($this->values[$key]);
    }

    public function forgetPrefix(string $prefix): void
    {
        foreach (array_keys($this->values) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                unset($this->values[$key]);
            }
        }
    }
}

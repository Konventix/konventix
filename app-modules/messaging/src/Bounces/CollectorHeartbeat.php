<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Illuminate\Support\Facades\Cache;

/**
 * When each configured bounce mailbox last finished a clean pass (#562 §12,
 * R9): one map in the persistent cache store, rewritten by every collector
 * run for the mailboxes configured at that moment — a mailbox that failed
 * keeps its previous value, a removed one drops out, and one that was tried
 * but has never finished a clean pass reads 0, so the stale alert fires for
 * a mailbox misconfigured from the start. The gauge closure reads only this
 * map; an instance without a mailbox emits no row.
 */
final class CollectorHeartbeat
{
    public const string CACHE_KEY = 'messaging:bounces:heartbeats';

    /**
     * @param  list<string>  $labels  every mailbox configured for this run
     * @param  array<string, int>  $succeeded  label => unix time of this run's clean pass
     * @param  list<string>  $attempted  the labels this run opened (a starved one was not)
     */
    public function record(array $labels, array $succeeded, array $attempted = []): void
    {
        $previous = $this->read();
        $map = [];

        foreach ($labels as $label) {
            $at = $succeeded[$label] ?? $previous[$label] ?? (in_array($label, $attempted, true) ? 0 : null);

            if ($at !== null) {
                $map[$label] = $at;
            }
        }

        Cache::store((string) config('cache.persistent_store'))->forever(self::CACHE_KEY, $map);
    }

    /**
     * @return array<string, int>
     */
    public function read(): array
    {
        $value = Cache::store((string) config('cache.persistent_store'))->get(self::CACHE_KEY);

        return is_array($value) ? array_filter($value, 'is_int') : [];
    }

    /**
     * @return list<array{0: float, 1: list<string>}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->read() as $label => $at) {
            $rows[] = [(float) $at, [(string) $label]];
        }

        return $rows;
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Identity\BotGuard;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Konventix\Platform\Observability\Metrics;
use Throwable;

/**
 * The Tor Project's bulk exit list, kept in the cache with its age (#768,
 * D-BOT-01).
 *
 * `refresh()` runs hourly (`identity:refresh-tor-exit-list`). It never throws
 * and never touches the stored list unless it holds a better one: a failed
 * request, a non-2xx answer or an answer with fewer than `tor.min_entries`
 * addresses leaves the last good list standing. Registration must never break
 * because check.torproject.org is down.
 *
 * `contains()` is the question registration asks. A list that is empty or
 * older than `tor.max_age_hours` is not trusted and answers false for every
 * address: an old list blocks people who have since stopped using that address
 * more reliably than it stops bots, so no list is the safer failure.
 *
 * Addresses are stored in their canonical form (`inet_ntop(inet_pton())`), so
 * an IPv6 address in the list and the one on the request compare equal however
 * either was written.
 */
final class TorExitList
{
    private const string KEY = 'identity:tor-exit-list';

    public function contains(?string $ip): bool
    {
        if ($ip === null || ! $this->usable()) {
            return false;
        }

        $canonical = self::canonical($ip);

        return $canonical !== null && isset($this->stored()['ips'][$canonical]);
    }

    /** Seconds since the list was fetched, null when none ever was. */
    public function ageSeconds(): ?int
    {
        $stored = $this->stored();

        return $stored === null ? null : max(0, now()->getTimestamp() - $stored['fetched_at']);
    }

    /** Whether the list is worth trusting: not empty, not older than the maximum. */
    public function usable(): bool
    {
        $stored = $this->stored();

        if ($stored === null || $stored['ips'] === []) {
            return false;
        }

        return $this->ageSeconds() <= (int) config('identity.bot_guard.tor.max_age_hours') * 3600;
    }

    /**
     * Fetches the list and replaces the stored one when the answer is a real list.
     */
    public function refresh(): bool
    {
        $ips = $this->fetch();

        if ($ips === null) {
            app(Metrics::class)->increment('identity_tor_exit_list_refreshes_total', ['outcome' => 'failed']);

            return false;
        }

        $this->store()->put(self::KEY, ['fetched_at' => now()->getTimestamp(), 'ips' => array_fill_keys($ips, true)], now()->addDays(7));
        app(Metrics::class)->increment('identity_tor_exit_list_refreshes_total', ['outcome' => 'ok']);

        return true;
    }

    /**
     * @return list<string>|null null for anything that is not a usable list
     */
    private function fetch(): ?array
    {
        try {
            $response = Http::timeout(15)->connectTimeout(5)->accept('text/plain')->get((string) config('identity.bot_guard.tor.list_url'));
        } catch (Throwable $e) {
            // The class only: a URL or message from the HTTP client is nobody's business in a log.
            logger()->warning('identity.tor_exit_list.fetch_failed', ['exception' => $e::class]);

            return null;
        }

        if (! $response->successful()) {
            logger()->warning('identity.tor_exit_list.fetch_failed', ['status' => $response->status()]);

            return null;
        }

        $ips = [];

        foreach (preg_split('/\R/', $response->body()) ?: [] as $line) {
            $canonical = self::canonical(trim($line));

            if ($canonical !== null) {
                $ips[$canonical] = $canonical;
            }
        }

        if (count($ips) < (int) config('identity.bot_guard.tor.min_entries')) {
            logger()->warning('identity.tor_exit_list.too_short', ['entries' => count($ips)]);

            return null;
        }

        return array_values($ips);
    }

    /** @return array{fetched_at: int, ips: array<string, true>}|null */
    private function stored(): ?array
    {
        $value = $this->store()->get(self::KEY);

        return is_array($value) && isset($value['fetched_at'], $value['ips']) && is_array($value['ips']) ? $value : null;
    }

    /** On the persistent store: an evicted list would silently stop blocking until the next hour. */
    private function store(): Repository
    {
        return Cache::store((string) config('cache.persistent_store'));
    }

    private static function canonical(string $ip): ?string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : @inet_pton($ip);

        return $packed === false ? null : (inet_ntop($packed) ?: null);
    }
}

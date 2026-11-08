<?php

declare(strict_types=1);

namespace Konventix\Platform\Analytics;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The server half of the same-origin relay (#90, D-ANA-03): the tracker
 * script and the events travel through the brand's own host, so the page's
 * CSP keeps `'self'` and a blocker of third-party hosts does not skew the
 * funnel. The Konventix website does the same in nginx.
 *
 * Nothing here may hold an Octane worker: every call has a short connect and
 * read timeout, the script is cached for six hours with a stale copy kept
 * for a week, and events are neither queued nor retried: a lost event is a
 * lost event.
 */
final class PlausibleRelay
{
    /** How long a fetched script is served without asking the instance again. */
    public const SCRIPT_FRESH_SECONDS = 21600;

    /** How long a stale copy stays, to answer when the instance is down. */
    private const SCRIPT_KEEP_SECONDS = 604800;

    /** The most a script response may weigh; the real one is about 6 KB. */
    private const SCRIPT_MAX_BYTES = 262144;

    /** The most an event body may weigh (a few KB; the real ones are under 1 KB). */
    public const EVENT_MAX_BYTES = 4096;

    /** The keys of Plausible's event payload; everything else is dropped. */
    private const EVENT_KEYS = ['n', 'u', 'd', 'r', 'p', 'i', 'h', 'v', 'sd', 'e', '$'];

    public function __construct(private readonly AnalyticsSettings $settings) {}

    /**
     * The tracker's source for this site, or null when neither the instance
     * nor the cache can supply it (the caller answers 502).
     */
    public function script(string $scriptId): ?string
    {
        $key = 'analytics:script:'.$scriptId;
        $entry = Cache::get($key);

        if (is_array($entry) && is_string($entry['body'] ?? null) && ($entry['at'] ?? 0) > time() - self::SCRIPT_FRESH_SECONDS) {
            return $entry['body'];
        }

        $stale = is_array($entry) && is_string($entry['body'] ?? null) ? $entry['body'] : null;
        $base = $this->settings->instanceUrl();

        // One worker refreshes; the others keep answering from the stale copy.
        if ($base === null || ($stale !== null && ! Cache::add($key.':refreshing', 1, 10))) {
            return $stale;
        }

        try {
            $response = Http::connectTimeout(2)->timeout(4)->withHeaders(['Accept' => 'application/javascript'])
                ->get($base.'/js/'.$scriptId.'.js');
            $body = $response->body();

            if ($response->successful() && $body !== '' && strlen($body) <= self::SCRIPT_MAX_BYTES) {
                Cache::put($key, ['body' => $body, 'at' => time()], self::SCRIPT_KEEP_SECONDS);

                return $body;
            }
        } catch (Throwable) {
            // The stale copy below, or a 502 for the caller.
        } finally {
            Cache::forget($key.':refreshing');
        }

        return $stale;
    }

    /**
     * Passes one event on. The payload is parsed, reduced to Plausible's own
     * keys and sizes, and pinned to the brand's site, so the relay cannot be
     * used to write into another site on the instance. Returns whether the
     * instance took it.
     */
    public function event(string $scriptId, string $body, ?string $ip, ?string $userAgent): bool
    {
        $payload = $this->cleanPayload($scriptId, $body);
        $base = $this->settings->instanceUrl();

        if ($payload === null || $base === null) {
            return false;
        }

        try {
            return Http::connectTimeout(2)->timeout(3)
                ->withHeaders(array_filter([
                    'User-Agent' => $userAgent ?? 'Mozilla/5.0',
                    'X-Forwarded-For' => $ip,
                ]))
                ->withBody(json_encode($payload, JSON_THROW_ON_ERROR), 'application/json')
                ->post($base.'/api/event')
                ->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|null null for anything that is not a usable event
     */
    public function cleanPayload(string $scriptId, string $body): ?array
    {
        $decoded = json_decode($body, true);

        if (! is_array($decoded) || array_is_list($decoded) || ! is_string($decoded['n'] ?? null) || ! is_string($decoded['u'] ?? null)) {
            return null;
        }

        $payload = array_intersect_key($decoded, array_flip(self::EVENT_KEYS));

        $url = UrlMasker::cleanUrl($decoded['u']);

        if ($url === null || strlen($decoded['n']) > 120) {
            return null;
        }

        $payload['u'] = $url;

        // The site is the brand's, whatever the browser says: the domain is
        // baked into the tracker the instance issued for this id.
        $domain = $this->domainOf($scriptId);

        if ($domain !== null) {
            $payload['d'] = $domain;
        } elseif (! is_string($payload['d'] ?? null)) {
            return null;
        }

        if (isset($payload['r']) && (! is_string($payload['r']) || strlen($payload['r']) > 2000)) {
            unset($payload['r']);
        }

        if (isset($payload['p'])) {
            $payload['p'] = $this->cleanProps($payload['p']);
        }

        return $payload;
    }

    /**
     * @return array<string, string>
     */
    private function cleanProps(mixed $props): array
    {
        if (! is_array($props)) {
            return [];
        }

        $clean = [];

        foreach ($props as $key => $value) {
            if (count($clean) >= 10) {
                break;
            }

            if (is_string($key) && strlen($key) <= 60 && (is_string($value) || is_int($value) || is_float($value))) {
                $clean[$key] = substr((string) $value, 0, 120);
            }
        }

        return $clean;
    }

    /** The site domain the cached tracker carries, if the cache has it. */
    private function domainOf(string $scriptId): ?string
    {
        $script = $this->script($scriptId);

        if ($script !== null && preg_match('/domain:"([a-z0-9.-]{1,253})"/i', $script, $match) === 1) {
            return $match[1];
        }

        return null;
    }
}

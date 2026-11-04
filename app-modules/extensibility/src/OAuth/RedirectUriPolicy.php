<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

/**
 * Which redirect URIs a client may register (OAuth 2.1 §2.3.1, RFC 8252):
 *
 * - `https` with a host; or
 * - `http` ONLY to a loopback host (`localhost`, `127.0.0.1`, `[::1]`), for
 *   native apps that listen on a local port;
 * - never a fragment, never userinfo, never a wildcard, never another scheme
 *   (no `javascript:`, no `data:`, no private-use schemes), never a relative
 *   URI, bounded length.
 *
 * The match at authorization time is exact (the authorization server library
 * compares the string; only a loopback IP's port may differ, per RFC 8252 §7.3).
 */
final class RedirectUriPolicy
{
    private const int MAX_LENGTH = 2000;

    private const array LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    public static function accepts(string $uri): bool
    {
        if ($uri === '' || strlen($uri) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f*\\\\]/', $uri) === 1) {
            return false;
        }

        $parts = parse_url($uri);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        // parse_url drops an empty fragment marker; a literal '#' anywhere is refused outright.
        if (str_contains($uri, '#')) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        return match ($scheme) {
            'https' => $host !== '',
            'http' => in_array($host, self::LOOPBACK, true),
            default => false,
        };
    }

    /**
     * The host shown on the consent screen: where the person lands after approving.
     */
    public static function host(string $uri): string
    {
        return strtolower((string) (parse_url($uri, PHP_URL_HOST) ?? ''));
    }

    public static function isLoopback(string $uri): bool
    {
        return in_array(self::host($uri), self::LOOPBACK, true);
    }
}

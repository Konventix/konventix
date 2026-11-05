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
     * The host shown on the consent screen: where the person lands after
     * approving, in its ASCII (punycode) form, so a look-alike made of other
     * scripts cannot read as the real thing. An address that cannot be
     * converted is shown as it is, flagged by `isInternational()`.
     */
    public static function host(string $uri): string
    {
        $host = mb_strtolower((string) (parse_url($uri, PHP_URL_HOST) ?? ''));

        if ($host === '' || preg_match('/^[\x21-\x7e]+$/', $host) === 1) {
            return $host;
        }

        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : false;

        return is_string($ascii) && $ascii !== '' ? $ascii : $host;
    }

    /** The host as people read it (decoded from punycode), for showing beside `host()`. */
    public static function displayHost(string $uri): string
    {
        $host = self::host($uri);

        if (! str_contains($host, 'xn--') || ! function_exists('idn_to_utf8')) {
            return $host;
        }

        $unicode = idn_to_utf8($host, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return is_string($unicode) && $unicode !== '' ? $unicode : $host;
    }

    /** True when the host uses anything beyond plain ASCII letters (an internationalised name). */
    public static function isInternational(string $uri): bool
    {
        $host = mb_strtolower((string) (parse_url($uri, PHP_URL_HOST) ?? ''));

        return preg_match('/[^\x00-\x7f]/', $host) === 1 || str_contains($host, 'xn--');
    }

    /**
     * True when one label (or text) mixes letters of more than one of the
     * scripts that are commonly swapped for look-alikes — Latin, Cyrillic,
     * Greek — the classic homograph. Also used on the client's name.
     */
    public static function mixesScripts(string $text): bool
    {
        foreach (preg_split('/[.\s]+/u', $text) ?: [] as $word) {
            $scripts = array_filter([
                preg_match('/\p{Latin}/u', $word) === 1,
                preg_match('/\p{Cyrillic}/u', $word) === 1,
                preg_match('/\p{Greek}/u', $word) === 1,
            ]);

            if (count($scripts) > 1) {
                return true;
            }
        }

        return false;
    }

    public static function isLoopback(string $uri): bool
    {
        return in_array(self::host($uri), self::LOOPBACK, true);
    }
}

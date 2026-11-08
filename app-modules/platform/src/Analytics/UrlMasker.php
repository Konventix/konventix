<?php

declare(strict_types=1);

namespace Konventix\Platform\Analytics;

/**
 * Turns a route into the URL Plausible gets to see (#90, D-ANA-02): the
 * route's own URI pattern, every parameter replaced by `:name` unless it is a
 * public slug on the allow-list below. An id, a token or a reference never
 * leaves the visitor's browser, because the pattern is all the server ever
 * puts into the page; the client adds only the query keys `utm_*` and `ref`.
 *
 * Masking is the default and the allow-list is the exception, so a route
 * added tomorrow cannot leak by being forgotten. Adding an entry is a
 * privacy decision: it must be a slug an operator typed to be read in a URL
 * (an event, a page, a news item), never something minted per person or per
 * order. `AnalyticsMaskingTest` walks every GET route and fails otherwise.
 */
final class UrlMasker
{
    /**
     * Route name => parameter names that are public slugs.
     *
     * @var array<string, list<string>>
     */
    public const PUBLIC_SLUGS = [
        'event.show' => ['event'],
        'registration.attendees.index' => ['slug'],
        'agenda.programme' => ['slug'],
        'competition.event.tournaments' => ['slug'],
        'competition.page' => ['slug'],
        'competition.match.page' => ['slug'],
        'competition.team.page' => ['slug'],
        'gallery.show' => ['slug'],
        'gallery.images' => ['slug'],
        'faq.legacy.category' => ['categorySlug'],
        'content.show' => ['slug'],
        'platform.pages.show' => ['slug'],
        'policies.show' => ['slug'],
        'commerce.shop.show' => ['slug'],
        'venue.show' => ['venue'],
    ];

    /**
     * @param  array<string, mixed>  $parameters  the raw URL values by parameter name (never bound models)
     */
    public static function mask(string $uri, ?string $routeName, array $parameters): string
    {
        $open = self::PUBLIC_SLUGS[$routeName ?? ''] ?? [];

        $path = preg_replace_callback(
            '/\/?\{(\w+)(?::\w+)?(\?)?\}/',
            static function (array $match) use ($open, $parameters): string {
                $name = $match[1];
                $value = $parameters[$name] ?? null;
                $prefix = str_starts_with($match[0], '/') ? '/' : '';

                if (($match[2] ?? '') === '?' && ($value === null || $value === '')) {
                    return '';
                }

                if (in_array($name, $open, true) && is_string($value) && self::isSlug($value)) {
                    return $prefix.$value;
                }

                return $prefix.':'.$name;
            },
            '/'.ltrim($uri, '/'),
        );

        return is_string($path) && $path !== '' ? $path : '/';
    }

    /**
     * A slug an operator would type: lower-case words with dashes. A value
     * with the length of a ULID is refused even if some route puts one in a slug
     * position, so an id can never ride a slug allow-list.
     */
    public static function isSlug(string $value): bool
    {
        return strlen($value) <= 80
            && preg_match('/^[A-Za-z0-9]+(?:[-_][A-Za-z0-9]+)*$/', $value) === 1
            && preg_match('/^[0-9A-Za-z]{26}$/', $value) !== 1;
    }

    /**
     * An absolute or relative URL reduced to its path plus the allowed query
     * keys, for events that arrive from the browser (the relay re-checks what
     * the client already did).
     */
    public static function cleanUrl(string $url): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        $query = [];

        if (isset($parts['query'])) {
            parse_str($parts['query'], $pairs);

            foreach ($pairs as $key => $value) {
                if (is_string($value) && self::keepsQueryKey((string) $key) && preg_match('/^[\w.~+ -]{1,100}$/', $value) === 1) {
                    $query[(string) $key] = $value;
                }
            }
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '/')
            .($query === [] ? '' : '?'.http_build_query($query));
    }

    public static function keepsQueryKey(string $key): bool
    {
        return $key === 'ref' || preg_match('/^utm_[a-z_]{1,30}$/', $key) === 1;
    }
}

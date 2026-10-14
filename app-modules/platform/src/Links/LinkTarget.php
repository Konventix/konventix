<?php

declare(strict_types=1);

namespace Konventix\Platform\Links;

/**
 * What an operator may point a link at that every visitor clicks: a footer
 * entry, a menu item, a social-link block. A root-relative path, an absolute
 * http(s) URL, a mailto address — and since 2026-10-14 a fixed list of app
 * schemes a LAN party actually links to (TeamSpeak, Discord, Steam, Mumble),
 * which hand the link to a program on the visitor's machine instead of
 * opening a page. The list is closed on purpose: `javascript:`, `data:`,
 * `file:`, `vbscript:` and anything unknown stay refused, so a link can never
 * run script in the page. The console warns before saving a new app link
 * (`resources/js/lib/appLinks.ts` carries the same list; a test keeps the
 * two in step).
 */
final class LinkTarget
{
    /** @var list<string> */
    public const array APP_SCHEMES = ['ts3server', 'teamspeak', 'discord', 'steam', 'mumble'];

    /** Case-insensitive like a browser reads schemes; anchored at the start, the rest is the destination's own. */
    public const string PATTERN = '#^(/|https?://|mailto:|(?:ts3server|teamspeak|discord|steam|mumble)://)#i';

    private function __construct() {}

    /** The `regex:` rule string for array-style validation rules. */
    public static function rule(): string
    {
        return 'regex:'.self::PATTERN;
    }

    /** Whether the URL opens one of the app schemes rather than a page. */
    public static function isAppLink(?string $url): bool
    {
        if ($url === null) {
            return false;
        }

        $scheme = strtolower((string) strstr($url, '://', true));

        return in_array($scheme, self::APP_SCHEMES, true);
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Messaging\Mail;

use Konventix\Platform\Theming\ContrastRatio;

/**
 * A theme colour as a mail client reads it: `#rrggbb`.
 *
 * Theme tokens are CSS Color 4 strings (`hsl(0 0% 9%)`, space syntax), which
 * a browser reads and a mail client often does not — Outlook's Word engine
 * and several webmail sanitizers drop the declaration, and a header whose
 * background was the dropped one turns white (#629). Mail therefore wears
 * the plain hex form, which every client has understood since the nineties.
 *
 * The shapes understood are exactly the ones the theme validator lets into
 * storage (`ContrastRatio::parseColor()`: hex, `rgb()`/`rgba()`,
 * `hsl()`/`hsla()` with commas or spaces, a `deg` hue unit), so a stored
 * token always converts. An alpha channel is ignored, as it is by the
 * validator's own contrast check — a mail has no colour behind a header to
 * blend with.
 */
final class MailColor
{
    private function __construct() {}

    /**
     * The colour as lower-case `#rrggbb`, or null when the value is none of
     * the understood shapes (a legacy column nobody validated, a hand-edited
     * row). A caller whose colour has a partner — the header's text on its
     * background — picks the fallback itself, since it must replace both.
     */
    public static function hex(string $value): ?string
    {
        $rgb = ContrastRatio::parseColor($value);

        if ($rgb === null) {
            return null;
        }

        return sprintf('#%02x%02x%02x', $rgb['r'], $rgb['g'], $rgb['b']);
    }

    /**
     * The colour as `#rrggbb`, or `$fallback` (returned as given) when it
     * does not parse.
     */
    public static function hexOr(string $value, string $fallback): string
    {
        return self::hex($value) ?? $fallback;
    }
}

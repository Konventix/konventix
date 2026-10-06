<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches\Tmt2;

use Normalizer;

/**
 * The participant-controlled strings of a TMT2 match body, filtered on our
 * side. TMT2 turns a team name into `mp_teamname_N "<name>"` rcon commands,
 * so a name like `x"; rcon_password …; "` would run commands on the game
 * server if TMT2 did not escape it; TMT2's escaping is not relied on (0.21.0
 * final review). Same approach as `ChatLineSanitizer`: NFKC first (a
 * fullwidth `＂` or `；` becomes the ASCII character the allowlist then
 * removes), then an allowlist, then a length cap, and a second pass because
 * removing a character can leave two that compose.
 */
final class Tmt2Text
{
    /** CS2's `mp_teamname_N` shows at most 32 characters. */
    public const int TEAM_NAME_MAX = 32;

    private const string UNSAFE_NAME = '/[^\p{L}\p{N} _.\-]/u';

    private const string UNSAFE_MAP = '/[^A-Za-z0-9_.\-\/]/';

    /**
     * Letters, digits, space and `-_.` only, collapsed, trimmed and cut to
     * 32 characters; `$fallback` when nothing is left.
     */
    public static function teamName(string $name, string $fallback): string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return $fallback;
        }

        $kept = self::keepSafe(self::keepSafe($name));
        $kept = trim((string) preg_replace('/ {2,}/', ' ', $kept));

        // Graphemes first so ordinary text is never cut inside a character,
        // then code points, which bound the length for real (a grapheme has
        // no length bound).
        if ((int) grapheme_strlen($kept) > self::TEAM_NAME_MAX) {
            $kept = (string) grapheme_substr($kept, 0, self::TEAM_NAME_MAX);
        }

        if (mb_strlen($kept) > self::TEAM_NAME_MAX) {
            $kept = mb_substr($kept, 0, self::TEAM_NAME_MAX);
        }

        $kept = trim($kept);

        return $kept === '' ? $fallback : $kept;
    }

    /** A map name as a path-ish token: `[A-Za-z0-9_.-/]` only. */
    public static function mapName(string $name): string
    {
        return (string) preg_replace(self::UNSAFE_MAP, '', $name);
    }

    /** A SteamID64 is digits; anything else is not one and is not sent. */
    public static function isSteamId(string $id): bool
    {
        return preg_match('/^[0-9]{1,20}$/', $id) === 1;
    }

    private static function keepSafe(string $text): string
    {
        $normalised = Normalizer::normalize($text, Normalizer::FORM_KC);

        return (string) preg_replace(self::UNSAFE_NAME, '', is_string($normalised) ? $normalised : '');
    }
}

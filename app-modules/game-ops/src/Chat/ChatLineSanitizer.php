<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

use Normalizer;

/**
 * What of a web line may be said in a CS2 server (spec A4.2, Review Focus
 * 2). rcon runs `;`-separated commands, and a quote ends `say`'s argument
 * (`"; quit`), so this is an allowlist, not a blocklist:
 *
 * 1. NFKC first, so a fullwidth `；` or `＂` becomes the ASCII character the
 *    allowlist then removes, and ligatures become letters;
 * 2. keep letters and digits of every script, the space (U+0020 only — a
 *    newline, tab or any other separator is dropped), and
 *    `.,!?:()+-_/'#@&%*=<>[]`; everything else goes — `"`, `;`, `\`,
 *    control and format characters, combining marks, emoji;
 * 3. collapse runs of spaces and trim;
 * 4. cut to `game-ops.chat.max_line` (120) graphemes, the last one `…`.
 *
 * Null when nothing is left: an empty line is never sent.
 *
 * The same line passes here up to three times (the relay listener's body,
 * its full `[Web] …` line, `say()`), so the result is a fixed point:
 * `forRcon(forRcon($x)) === forRcon($x)`. Two things make it one. `…` is
 * kept as it is — NFKC would turn the cut's own ellipsis into `...` and
 * cut the line again, shorter — and is allowed, which is harmless to rcon.
 * And normalising runs a second time after the filter, because removing a
 * character can leave two that compose (`ᄀ;ᅡ` → `가`).
 */
final class ChatLineSanitizer
{
    private const string ELLIPSIS = '…';

    private const string UNSAFE = '/[^\p{L}\p{N} .,!?:()+\-_\/\'#@&%*=<>\[\]…]/u';

    public static function forRcon(string $line): ?string
    {
        // Not valid UTF-8: nothing in it can be trusted to be safe to say.
        if (! mb_check_encoding($line, 'UTF-8')) {
            return null;
        }

        $kept = self::keepSafe($line);
        $kept = $kept === null ? null : self::keepSafe($kept);

        if ($kept === null) {
            return null;
        }

        $collapsed = trim((string) preg_replace('/ {2,}/', ' ', $kept));

        if ($collapsed === '') {
            return null;
        }

        $max = max(2, (int) config('game-ops.chat.max_line', 120));

        if ((int) grapheme_strlen($collapsed) > $max) {
            $collapsed = rtrim((string) grapheme_substr($collapsed, 0, $max - 1)).self::ELLIPSIS;
        }

        return $collapsed;
    }

    /** NFKC everywhere but on `…`, then only the allowlist. */
    private static function keepSafe(string $line): ?string
    {
        $pieces = [];

        foreach (explode(self::ELLIPSIS, $line) as $piece) {
            $normalised = Normalizer::normalize($piece, Normalizer::FORM_KC);

            if (! is_string($normalised)) {
                return null;
            }

            $pieces[] = $normalised;
        }

        $kept = preg_replace(self::UNSAFE, '', implode(self::ELLIPSIS, $pieces));

        return is_string($kept) ? $kept : null;
    }
}

<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Illuminate\Support\Str;

/**
 * The excerpt of a long text around the first word the person searched for
 * (#677, D-SRC-05): plain text only, cut in PHP.
 *
 * `ts_headline` would run per row in the database and marks hits with
 * delimiters that have to be stripped again; the source already loaded the
 * row, so it is cheaper and safer to cut the text here. The result is what the
 * palette prints as text: Markdown markup is dropped (links keep their label,
 * images their alt text), HTML tags are dropped, whitespace and control
 * characters collapse to single spaces, and nothing is interpreted.
 *
 * Matching is accent- and case-insensitive ("muller" finds "Müller"), and a
 * search word matches a longer word that starts with it, as full text does for
 * the last word typed.
 */
final class Snippet
{
    /** Characters kept on each side of the hit. */
    public const int RADIUS = 60;

    /** Looking further than this into a text costs more than it shows. */
    private const int SCAN = 20000;

    public static function around(?string $text, string $term, int $radius = self::RADIUS, bool $markdown = true): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $plain = self::plain(mb_substr($text, 0, self::SCAN), $markdown);
        $words = self::words($term);

        if ($plain === '' || $words === []) {
            return null;
        }

        [$folded, $origin] = self::fold($plain);

        // Every word must be in the text, as full text asks for every word:
        // a row found through another column shows no excerpt.
        $at = null;

        foreach ($words as $word) {
            $found = self::findWord($folded, $word);

            if ($found === null) {
                return null;
            }

            $at = $at === null ? $found : min($at, $found);
        }

        $hit = $origin[$at];
        $start = max(0, $hit - $radius);

        // Begin on a word boundary, not in the middle of a word.
        if ($start > 0) {
            $space = mb_strpos($plain, ' ', $start);
            $start = $space !== false && $space < $hit ? $space + 1 : $start;
        }

        $length = 2 * $radius + 20;
        $excerpt = trim(mb_substr($plain, $start, $length));
        $more = $start + $length < mb_strlen($plain);

        return ($start > 0 ? '…' : '').$excerpt.($more ? '…' : '');
    }

    /**
     * Markdown and HTML markup removed, whitespace flattened. With `$markdown`
     * off (text a visitor typed, such as a support message) only the
     * whitespace and control characters are flattened: it is shown as written,
     * never interpreted.
     */
    public static function plain(string $markdown, bool $interpret = true): string
    {
        if (! $interpret) {
            return trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $markdown));
        }

        $text = (string) preg_replace('/^\s*(?:```|~~~)[^\n]*$/mu', ' ', $markdown);
        $text = (string) preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $text);
        $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text);
        $text = (string) preg_replace('/<\/?[a-zA-Z!][^>]*>/u', ' ', $text);
        $text = (string) preg_replace('/^\s{0,3}(?:#{1,6}\s+|>\s?|[-*+]\s+|\d+[.)]\s+)/mu', '', $text);
        $text = (string) preg_replace('/(\*\*|__|~~|`)/u', '', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])[*_]|[*_](?![\p{L}\p{N}])/u', '', $text);

        return trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $text));
    }

    /**
     * @return list<string> the folded words of the term
     */
    private static function words(string $term): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $term, $found);

        return array_values(array_unique(array_map(
            static fn (string $word): string => self::fold($word)[0],
            $found[0],
        )));
    }

    /**
     * @return array{0: string, 1: list<int>} the lower-cased, accent-free text, and for each of its characters the index of the character it came from
     */
    private static function fold(string $text): array
    {
        $folded = '';
        $origin = [];

        foreach (mb_str_split($text) as $index => $char) {
            $plain = Str::lower(Str::ascii($char));
            $plain = $plain === '' ? Str::lower($char) : $plain;

            foreach (mb_str_split($plain) as $piece) {
                $folded .= $piece;
                $origin[] = $index;
            }
        }

        return [$folded, $origin];
    }

    /**
     * The first place a word of the folded text starts with `$word`, else the
     * first place it occurs inside one (the plain "contains" of the list pages).
     */
    private static function findWord(string $folded, string $word): ?int
    {
        // One pass with a look-behind. Stepping `mb_strpos()` from hit to hit
        // and cutting out the character before each re-counts the text from
        // its start every time: a term that occurs only inside words, over
        // 20,000 characters, took half a second per row.
        $matched = preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'/u', $folded, $match, PREG_OFFSET_CAPTURE);

        if ($matched === 1) {
            return mb_strlen(substr($folded, 0, $match[0][1]));
        }

        $inside = mb_strpos($folded, $word);

        return $inside === false ? null : $inside;
    }
}

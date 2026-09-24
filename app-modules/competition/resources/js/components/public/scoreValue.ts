import { getActiveLanguage } from 'laravel-vue-i18n';

/**
 * The locale to format a score's digits in: the reader's own active
 * language (#338), falling back to the document's own `lang` (set from the
 * brand locale, `.ai/rules/js.md`'s BFSG note) and then to German, the
 * locale this file printed unconditionally before.
 *
 * `getActiveLanguage()` can answer a formal variant (`de_formal`) whose
 * underscore `Intl.NumberFormat` does not accept as a language tag; the
 * variant itself carries nothing digits care about, so it is enough to
 * turn it into a syntactically valid subtag rather than resolve it away.
 */
function scoreLocale(): string {
    const active = getActiveLanguage();

    if (active) {
        return active.replace(/_/g, '-');
    }

    if (typeof document !== 'undefined' && document.documentElement.lang) {
        return document.documentElement.lang;
    }

    return 'de-DE';
}

/**
 * A leaderboard value as the public standings print it (design §7.2).
 *
 * - An entrant with no verified score has no value (final review, part 1,
 *   I6), and gets a dash with **no unit** behind it: "— s" reads like a time
 *   of dash seconds (fix wave B, item 10).
 * - The number prints in the reader's own language (#338; previously a
 *   fixed `de-DE`), with exactly the stage's `decimals` places, so a lap
 *   time of 61.5 with two decimals reads "61,50 s" for a German reader and
 *   "61.50 s" for an English one. Without a setting (an older payload) it
 *   prints what it has, up to the three places the column stores.
 */
export function formatScore(
    value: number | null,
    unit: string,
    decimals: number | null = null,
): string {
    if (value === null) {
        return '—';
    }

    const number = new Intl.NumberFormat(
        scoreLocale(),
        decimals === null
            ? { maximumFractionDigits: 3 }
            : {
                  minimumFractionDigits: decimals,
                  maximumFractionDigits: decimals,
              },
    ).format(value);

    return `${number} ${unit}`;
}

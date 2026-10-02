const FALLBACK = 'de';

/**
 * Pure: map the active catalog locale (`de_formal`, `pt_BR`) to a BCP-47 tag
 * `Intl.NumberFormat` accepts. The `_formal` overlay is a wording variant, not
 * a number format; anything `Intl` would reject falls back to `de`.
 */
export function numberLocale(active: string | null | undefined): string {
    const tag = (active ?? '').replace(/_formal$/, '').replace(/_/g, '-');

    if (tag === '') {
        return FALLBACK;
    }

    try {
        return Intl.NumberFormat.supportedLocalesOf(tag).length > 0
            ? tag
            : FALLBACK;
    } catch {
        return FALLBACK;
    }
}

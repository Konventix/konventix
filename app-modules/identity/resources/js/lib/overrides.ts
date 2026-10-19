/**
 * "Configuration default, console override" for the console's cards (#533;
 * the console OIDC page of sub-project B uses the same). Pure functions so
 * the cards stay small and the rules are tested once.
 */

/** A stored value wins; null inherits. */
export function resolveOverride(
    stored: boolean | null,
    inherited: boolean,
): boolean {
    return stored ?? inherited;
}

/** Whether saving `after` turns an effective "on" into "off". */
export function turnsOff(
    before: boolean | null,
    inherited: boolean,
    after: boolean | null,
): boolean {
    return (
        resolveOverride(before, inherited) && !resolveOverride(after, inherited)
    );
}

/** More URLs than the provider's portal accepts (null: no limit). */
export function exceedsLimit(
    urls: readonly string[],
    limit: number | null,
): boolean {
    return limit !== null && urls.length > limit;
}

/** A write-only field left blank means "unchanged": send nothing. */
export function blankToNull(value: string): string | null {
    return value.trim() === '' ? null : value;
}

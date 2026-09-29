/**
 * The ping carries a version (build time in ms, board design §6); the page
 * refetches only for one newer than what it shows, so a burst of pings for
 * one change costs one fetch.
 */
export function isNewer(incoming: unknown, current: number): boolean {
    return (
        typeof incoming === 'number' &&
        Number.isFinite(incoming) &&
        incoming > current
    );
}

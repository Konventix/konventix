/**
 * Whether a selection is older than the one the page already wears. Inertia
 * also hands the router restored history pages (and `success` replays cached prefetches), whose
 * props carry the selection of their time; applying one would undo a newer
 * pick (a member picks B, presses Back, gets A) or request a stylesheet
 * hash that no longer exists. A brand reset only ever raises the
 * generation, so older means a lower one; within one generation the newest
 * is whatever a fresh server response (a visit, or the choice just saved)
 * carried, which `brandTheme.ts` is the only one to apply.
 */
export function isStaleSelection(
    appliedGeneration: number | null,
    generation: number | null,
): boolean {
    return (
        appliedGeneration !== null &&
        generation !== null &&
        generation < appliedGeneration
    );
}

/**
 * The tap/drag decision behind `BoardBlock.vue`'s `pointerup` handler (Task
 * 22/23 review): a small movement between `pointerdown` and `pointerup`
 * means the block was tapped, not dragged, and opens it; a bigger one
 * commits the drag; no active drag session (a `pointercancel` already reset
 * it, or `canDrag` was false so `pointerdown` never started one) means the
 * trailing pointer event decides nothing. Kept pure so it can be tested
 * without simulating real pointer events (the project's Vitest has no DOM).
 */
export function pointerOutcome(
    deltaPx: number,
    dragged: boolean,
): 'open' | 'move' | 'none' {
    if (!dragged) {
        return 'none';
    }

    return Math.abs(deltaPx) < 3 ? 'open' : 'move';
}

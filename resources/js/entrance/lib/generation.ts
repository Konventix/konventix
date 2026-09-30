/**
 * A counter that says whether the device the caller started for is still the
 * device on screen. Async work (a sync pass, a flush) captures `current()` when
 * it starts and checks `isCurrent()` before committing anything; a wipe or a new
 * pairing calls `bump()`, so a pass that was in flight cannot write the old
 * device's data back after the reset.
 */
export function createGeneration(): {
    current(): number;
    bump(): void;
    isCurrent(captured: number): boolean;
} {
    let value = 0;

    return {
        current: () => value,
        bump: () => {
            value += 1;
        },
        isCurrent: (captured) => captured === value,
    };
}

/**
 * Latest-wins gate for overlapping refetches (#374 review M-1): the poll, a
 * ping, a (re)subscription and a box-size change can all fetch at once, and
 * a slower, older response must not replace a newer board. `begin()` marks a
 * request as the newest; `isLatest(ticket)` is true only for that one.
 */
export function createLatestWins(): {
    begin: () => number;
    isLatest: (ticket: number) => boolean;
} {
    let latest = 0;

    return {
        begin: () => ++latest,
        isLatest: (ticket) => ticket === latest,
    };
}

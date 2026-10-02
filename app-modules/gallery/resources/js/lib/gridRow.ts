/**
 * The dense grid's arithmetic (spec §6): how many square tiles fit a row,
 * and after which tile the full-width panel goes so it opens under the
 * clicked image's row. Pure for Vitest.
 */
export function columnsFor(width: number, tile: number, gap: number): number {
    return Math.max(1, Math.floor((width + gap) / (tile + gap)));
}

export function rowOf(index: number, columns: number): number {
    return Math.floor(index / Math.max(1, columns));
}

export function rowEndIndex(
    index: number,
    columns: number,
    total: number,
): number {
    const cols = Math.max(1, columns);

    return Math.min(total - 1, (rowOf(index, cols) + 1) * cols - 1);
}

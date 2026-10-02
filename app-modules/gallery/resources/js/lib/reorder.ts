/** Image order for the console grid: drag a selection, or step one with the keyboard. */
export function moveSelection(
    ids: string[],
    selected: Set<string>,
    targetIndex: number,
): string[] {
    const moving = ids.filter((id) => selected.has(id));
    const before = ids.slice(0, targetIndex).filter((id) => !selected.has(id));
    const after = ids.slice(targetIndex).filter((id) => !selected.has(id));

    return [...before, ...moving, ...after];
}

export function moveOne(ids: string[], id: string, delta: -1 | 1): string[] {
    const from = ids.indexOf(id);
    const to = from + delta;

    if (from < 0 || to < 0 || to >= ids.length) {
        return ids;
    }

    const next = [...ids];
    [next[from], next[to]] = [next[to], next[from]];

    return next;
}

/** Where a dragged block lands when dropped on tile `overIndex`: before it, or after it when dropped on its far half. */
export function insertionIndex(overIndex: number, after: boolean): number {
    return after ? overIndex + 1 : overIndex;
}

/** One-based position of `id` in `ids`, or null when it is not there. */
export function positionOf(ids: string[], id: string): number | null {
    const index = ids.indexOf(id);

    return index < 0 ? null : index + 1;
}

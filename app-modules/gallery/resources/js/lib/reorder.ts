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

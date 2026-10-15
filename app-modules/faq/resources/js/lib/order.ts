/*
 * Copy of app-modules/sponsoring/resources/js/lib/order.ts: a module may not
 * import another module's resources/js, so the four pure helpers live here too.
 */
/**
 * Pure moves over an ordered list of sponsor ids (event sponsors design
 * D-SPO-03), shared by the Event › Sponsors page and the "Sponsors" block
 * editor. Each returns a new array; a move off either end, or an index out
 * of range, returns the list unchanged.
 */
export function moveUp(ids: readonly string[], index: number): string[] {
    const next = [...ids];

    if (index <= 0 || index >= ids.length) {
        return next;
    }

    [next[index - 1], next[index]] = [next[index], next[index - 1]];

    return next;
}

export function moveDown(ids: readonly string[], index: number): string[] {
    const next = [...ids];

    if (index < 0 || index >= ids.length - 1) {
        return next;
    }

    [next[index], next[index + 1]] = [next[index + 1], next[index]];

    return next;
}

/** Appends `id` unless the list already holds it. */
export function withId(ids: readonly string[], id: string): string[] {
    return ids.includes(id) ? [...ids] : [...ids, id];
}

export function withoutId(ids: readonly string[], id: string): string[] {
    return ids.filter((candidate) => candidate !== id);
}

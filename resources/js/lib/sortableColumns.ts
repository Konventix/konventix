import type { SortingState } from '@tanstack/vue-table';

type SortColumn = {
    id?: string;
    enableSorting?: boolean;
    meta?: { sortKey?: string };
};

/** The name the server sorts a column by: the meta sort key, else the column id. */
function keyOf(column: SortColumn): string {
    return column.meta?.sortKey ?? column.id ?? '';
}

/** Spec §4: a column marked sortable must be one the controller allows (compared by sort key). */
export function unsortableColumns(
    columns: SortColumn[],
    allowed: string[] | undefined,
): string[] {
    if (allowed === undefined) {
        return [];
    }

    return columns
        .filter(
            (column) =>
                column.enableSorting === true &&
                column.id !== undefined &&
                !allowed.includes(keyOf(column)),
        )
        .map(keyOf);
}

/** TanStack reports column ids; the page and the server speak sort keys. */
export function sortingToServer(
    columns: SortColumn[],
    sorting: SortingState,
): SortingState {
    return sorting.map((item) => {
        const column = columns.find((candidate) => candidate.id === item.id);

        return column === undefined ? item : { ...item, id: keyOf(column) };
    });
}

/** The reverse, so the header of the column behind the active sort key shows its arrow. */
export function sortingFromServer(
    columns: SortColumn[],
    sorting: SortingState,
): SortingState {
    return sorting.map((item) => {
        const column = columns.find(
            (candidate) =>
                candidate.id !== undefined && keyOf(candidate) === item.id,
        );

        return column?.id === undefined ? item : { ...item, id: column.id };
    });
}

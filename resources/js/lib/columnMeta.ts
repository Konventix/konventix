import type { ColumnDef, RowData } from '@tanstack/vue-table';

export type ColumnKind =
    | 'primary'
    | 'link'
    | 'text'
    | 'number'
    | 'date'
    | 'badge'
    | 'actions'
    | 'select'
    | 'custom';
export type ColumnAlign = 'left' | 'right';
export type ColumnPriority = 'high' | 'low';

declare module '@tanstack/vue-table' {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface ColumnMeta<TData extends RowData, TValue> {
        kind?: ColumnKind;
        align?: ColumnAlign;
        priority?: ColumnPriority;
        /** The server's sort name when it differs from the column id (accessor key). */
        sortKey?: string;
    }
}

export type ColumnBaseOptions = {
    label: string;
    sortable?: boolean;
    priority?: ColumnPriority;
    sortKey?: string;
};

function metaOf(
    kind: ColumnKind,
    align: ColumnAlign,
    options: Partial<ColumnBaseOptions>,
) {
    return {
        kind,
        align,
        priority: options.priority ?? ('high' as ColumnPriority),
        ...(options.sortKey !== undefined ? { sortKey: options.sortKey } : {}),
    };
}

/** The part of a data column that needs no rendering: id, accessor, header, sorting, meta. */
export function columnBase<T>(
    kind: ColumnKind,
    key: string,
    options: ColumnBaseOptions,
    align: ColumnAlign = 'left',
): ColumnDef<T> {
    return {
        id: key,
        accessorKey: key,
        header: options.label,
        enableSorting: options.sortable === true,
        meta: metaOf(kind, align, options),
    } as ColumnDef<T>;
}

/** The trailing actions column, without its (translated, rendered) header and cell. */
export function actionsBase<T>(): ColumnDef<T> {
    return {
        id: 'actions',
        enableSorting: false,
        meta: metaOf('actions', 'right', {}),
    } as ColumnDef<T>;
}

export function customBase<T>(
    id: string,
    options: ColumnBaseOptions & { align?: ColumnAlign },
): ColumnDef<T> {
    return {
        id,
        header: options.label,
        enableSorting: options.sortable === true,
        meta: metaOf('custom', options.align ?? 'left', options),
    } as ColumnDef<T>;
}

/** The name the server sorts by: the meta sort key, else the column id. */
export function sortKeyOf(column: ColumnDef<any, any>): string {
    return column.meta?.sortKey ?? String(column.id ?? '');
}

/** D-TBL-01/04: one primary column, first (or right after one leading select); actions, if any, last. */
export function assertColumns(columns: ColumnDef<any, any>[]): void {
    const kinds = columns.map((column) => column.meta?.kind);
    const primaries = kinds.filter((kind) => kind === 'primary').length;
    const selects = kinds.filter((kind) => kind === 'select').length;

    if (selects > 1) {
        throw new Error('col.select may be used once per table.');
    }

    if (selects === 1 && kinds[0] !== 'select') {
        throw new Error('col.select must be the first column.');
    }

    if (primaries > 1) {
        throw new Error('col.primary may be used once per table.');
    }

    const primaryAt = selects === 1 ? 1 : 0;

    if (primaries === 1 && kinds[primaryAt] !== 'primary') {
        throw new Error(
            selects === 1
                ? 'col.primary must directly follow col.select.'
                : 'col.primary must be the first column.',
        );
    }

    const actionsIndex = kinds.indexOf('actions');

    if (actionsIndex !== -1 && actionsIndex !== kinds.length - 1) {
        throw new Error('col.actions must be the last column.');
    }
}

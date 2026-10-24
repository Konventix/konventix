import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import type { VNode } from 'vue';
import { h } from 'vue';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { RowActions } from '@/components/ui/row-actions';
import { TableLink, TableNumber } from '@/components/ui/table';
import { actionsBase, columnBase, customBase } from '@/lib/columnMeta';
import type { ColumnBaseOptions } from '@/lib/columnMeta';
import { formatDate, formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import type { RowAction } from '@/lib/rowActions';
import type { Href } from '@/lib/tableLink';

export { assertColumns, sortKeyOf } from '@/lib/columnMeta';

type Key<T> = Extract<keyof T, string>;

/** Pages say what a column is; the table decides how it looks (D-TBL-08). */
export const col = {
    primary<T>(
        key: Key<T>,
        options: ColumnBaseOptions & {
            href: (row: T) => Href | null;
            external?: boolean;
            /** The link text when it is not the raw value (an enum's label). */
            text?: (row: T) => string;
            sub?: (row: T) => string | null;
        },
    ): ColumnDef<T> {
        return {
            ...columnBase<T>('primary', key, options),
            cell: ({ row }) => {
                const sub = options.sub?.(row.original) ?? null;

                return h('div', { class: 'flex flex-col' }, [
                    h(
                        TableLink,
                        {
                            href: options.href(row.original),
                            external: options.external ?? false,
                            variant: 'primary',
                        },
                        () =>
                            options.text?.(row.original) ??
                            String(row.original[key] ?? ''),
                    ),
                    sub
                        ? h('span', { class: 'text-xs text-text-muted' }, sub)
                        : null,
                ]);
            },
        };
    },

    link<T>(
        key: Key<T>,
        options: ColumnBaseOptions & {
            href: (row: T) => Href | null;
            text?: (row: T) => string;
            external?: boolean;
        },
    ): ColumnDef<T> {
        return {
            ...columnBase<T>('link', key, options),
            cell: ({ row }) =>
                h(
                    TableLink,
                    {
                        href: options.href(row.original),
                        external: options.external ?? false,
                    },
                    () =>
                        options.text?.(row.original) ??
                        String(row.original[key] ?? ''),
                ),
        };
    },

    text<T>(
        key: Key<T>,
        options: ColumnBaseOptions & {
            muted?: boolean;
            mono?: boolean;
            text?: (row: T) => string;
        },
    ): ColumnDef<T> {
        return {
            ...columnBase<T>('text', key, options),
            cell: ({ row }) =>
                h(
                    'span',
                    {
                        class: [
                            options.muted ? 'text-text-muted' : 'text-text',
                            options.mono ? 'font-mono text-xs' : '',
                        ],
                    },
                    options.text?.(row.original) ??
                        String(row.original[key] ?? '—'),
                ),
        };
    },

    number<T>(
        key: Key<T>,
        options: ColumnBaseOptions & {
            format?: 'int' | 'percent';
        },
    ): ColumnDef<T> {
        return {
            ...columnBase<T>('number', key, options, 'right'),
            cell: ({ row }) => {
                const raw = row.original[key] as unknown;

                return h(TableNumber, {
                    value:
                        raw === null || raw === undefined ? null : Number(raw),
                    format: options.format ?? 'int',
                });
            },
        };
    },

    /**
     * A money amount: the server's decimal string goes into `formatMoney`
     * as is, never through Number() (money rule #3). The currency comes from
     * the row when it carries one; without it the bare number is localised.
     */
    money<T>(
        key: Key<T>,
        options: ColumnBaseOptions & { currency?: (row: T) => string | null },
    ): ColumnDef<T> {
        return {
            ...columnBase<T>('number', key, options, 'right'),
            cell: ({ row }) => {
                const raw = row.original[key] as unknown as
                    string | null | undefined;

                return h(
                    'span',
                    { class: 'whitespace-nowrap tabular-nums' },
                    raw === null || raw === undefined
                        ? '—'
                        : formatMoney(raw, options.currency?.(row.original)),
                );
            },
        };
    },

    date<T>(
        key: Key<T>,
        options: ColumnBaseOptions & { style?: 'date' | 'datetime' },
    ): ColumnDef<T> {
        return {
            ...columnBase<T>('date', key, options),
            cell: ({ row }) => {
                const raw =
                    (row.original[key] as unknown as
                        string | null | undefined) ?? null;
                const text =
                    raw === null
                        ? '—'
                        : options.style === 'date'
                          ? formatDate(raw)
                          : formatDateTime(raw);

                const attributes = {
                    class: 'whitespace-nowrap tabular-nums text-text-muted',
                };

                // The machine-readable instant rides along (`<time
                // datetime>`, #217) so a screen reader or a copy-paste gets
                // the unambiguous value; the text is the reader's own zone.
                return raw === null || raw === ''
                    ? h('span', attributes, text)
                    : h('time', { ...attributes, datetime: raw }, text);
            },
        };
    },

    badge<T>(
        key: Key<T>,
        options: ColumnBaseOptions & {
            variant: (row: T) => BadgeVariants['variant'];
            text: (row: T) => string;
        },
    ): ColumnDef<T> {
        return {
            ...columnBase<T>('badge', key, options),
            cell: ({ row }) =>
                h(Badge, { variant: options.variant(row.original) }, () =>
                    options.text(row.original),
                ),
        };
    },

    actions<T>(
        actions: (row: T) => RowAction[],
        options: { label?: (row: T) => string } = {},
    ): ColumnDef<T> {
        return {
            ...actionsBase<T>(),
            header: () => h('span', { class: 'sr-only' }, trans('Actions')),
            cell: ({ row }) =>
                h(RowActions, {
                    actions: actions(row.original),
                    label:
                        options.label?.(row.original) ?? trans('More actions'),
                }),
        } as ColumnDef<T>;
    },

    /** The leading bulk-selection checkbox column (R19). */
    select<T>(
        id: string,
        options: { label: string; cell: (row: T) => VNode | string },
    ): ColumnDef<T> {
        const base = customBase<T>(id, { label: options.label });

        return {
            ...base,
            meta: { ...base.meta, kind: 'select' },
            cell: ({ row }) => options.cell(row.original),
        } as ColumnDef<T>;
    },

    custom<T>(
        id: string,
        options: ColumnBaseOptions & {
            cell: (row: T) => VNode | string;
            align?: 'left' | 'right';
        },
    ): ColumnDef<T> {
        return {
            ...customBase<T>(id, options),
            cell: ({ row }) => options.cell(row.original),
        };
    },
};

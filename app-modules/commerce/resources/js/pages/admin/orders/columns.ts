import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import type { VNode } from 'vue';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { show as showOrder } from '@/routes/admin/orders';
import {
    orderStatusLabel,
    reversalStatusLabel,
    settlesTypeLabel,
    taxTreatmentLabel,
} from '../../../lib/labels';
import type { OrderReversal, UnappliedPayment } from './reversals';
import { repaymentDeadline, reversalKindLabel } from './reversals';

export type OrderRow = {
    id: string;
    /** The short order reference the payer says at the desk (#359). */
    reference: string;
    /** Who owes the order; named only in the awaiting-settlement view. */
    payerName: string | null;
    /** The pending deferred payment's provider (#359, awaiting-settlement view). */
    pendingProvider: string | null;
    pendingProviderLabel: string | null;
    /** Calendar date (Y-m-d) the transfer or door payment is due. */
    settlementDueOn: string | null;
    /** When the payer was last reminded (ISO instant), or null. */
    remindedAt: string | null;
    /** Whole days past the due day in the brand's calendar; 0 when not overdue. */
    daysOverdue: number;
    settlesType: string;
    settlesId: string;
    status: string;
    currency: string;
    totalNet: string;
    totalGross: string;
    taxTreatment: string;
    provider: string | null;
    /** The provider's label and the booked method, if any (#359). */
    providerLabel: string | null;
    method: string | null;
    methodLabel: string | null;
    /** #295: the predecessor system a hand-copied order was paid in. */
    legacySource: string | null;
    /** Today in the brand's own calendar — the booking dialog's default day (#359). */
    brandToday: string;
    reversals: OrderReversal[];
    unappliedPayment: UnappliedPayment | null;
    paidAt: string | null;
    createdAt: string | null;
    invoice: {
        id: string;
        number: string;
        dueOn: string;
        documentReady: boolean;
    } | null;
};

const statusVariants: Record<string, BadgeVariants['variant']> = {
    pending: 'outline',
    paid: 'secondary',
    cancelled: 'destructive',
    payment_reversed: 'destructive',
    abandoned: 'outline',
};

const reversalVariants: Record<string, BadgeVariants['variant']> = {
    open: 'outline',
    final: 'destructive',
    withdrawn: 'secondary',
};

/** The list row: the order plus the text its primary column shows. */
export type OrderListRow = OrderRow & { number: string };

/**
 * Sort-eligible columns must stay in sync with the allowlist in
 * `OrderAdminController::index()` (`created_at`, `status`, `total_gross`).
 *
 * A function, not a constant: the headers are catalog lookups, and the
 * catalog is loaded after this module is imported (ADR-0068).
 */
export function orderColumns(): ColumnDef<OrderListRow>[] {
    return [
        // An order without an invoice yet still needs the way in, so the
        // number falls back to the label the row would otherwise lack.
        col.primary<OrderListRow>('number', {
            label: trans('Invoice'),
            href: (row) => showOrder(row.id),
        }),
        col.custom<OrderListRow>('settlesId', {
            label: trans('Settles'),
            cell: (row) =>
                h('span', { class: 'text-text-muted' }, [
                    h('span', {}, `${settlesTypeLabel(row.settlesType)} `),
                    h('span', { class: 'font-mono text-xs' }, row.settlesId),
                ]),
        }),
        col.custom<OrderListRow>('status', {
            label: trans('Status'),
            sortable: true,
            cell: (row) => {
                const deadline = repaymentDeadline(row.reversals);

                const badge = h(
                    Badge,
                    { variant: statusVariants[row.status] ?? 'outline' },
                    () => orderStatusLabel(row.status),
                );

                // #295: a paid order copied in from a predecessor system —
                // one small badge beside the status, the order page says
                // the rest.
                if (row.legacySource !== null) {
                    return h(
                        'span',
                        { class: 'flex flex-wrap items-baseline gap-1' },
                        [
                            badge,
                            h(Badge, { variant: 'outline' }, () =>
                                trans('Legacy'),
                            ),
                        ],
                    );
                }

                if (row.status !== 'payment_reversed' || deadline === null) {
                    return badge;
                }

                // The sale stands and the amount is owed again (ADR-0057
                // point 3); the status word alone does not say until when.
                return h(
                    'span',
                    { class: 'flex flex-wrap items-baseline gap-1' },
                    [
                        badge,
                        h(
                            'span',
                            { class: 'text-xs text-text-muted' },
                            trans('— owed again until :date', {
                                date: deadline,
                            }),
                        ),
                    ],
                );
            },
        }),
        col.custom<OrderListRow>('provider', {
            label: trans('Provider'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'text-text-muted' },
                    [row.providerLabel, row.methodLabel]
                        .filter((part) => part !== null)
                        .join(' · '),
                ),
        }),
        col.custom<OrderListRow>('totalGross', {
            label: trans('Total'),
            sortable: true,
            sortKey: 'total_gross',
            align: 'right',
            cell: (row) =>
                h('span', { class: 'tabular-nums' }, [
                    h('span', {}, formatMoney(row.totalGross, row.currency)),
                    h(
                        'span',
                        { class: 'ml-1 text-xs text-text-muted' },
                        taxTreatmentLabel(row.taxTreatment),
                    ),
                ]),
        }),
        col.custom<OrderListRow>('dueOn', {
            label: trans('Due'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'text-text-muted' },
                    row.paidAt !== null
                        ? trans('paid :time', {
                              time: formatDateTime(row.paidAt),
                          })
                        : formatCalendarDate(row.invoice?.dueOn) || '—',
                ),
        }),
        // #238: `col.date` renders through `formatDateTime()` — the instant
        // arrives as ISO 8601 and the browser owns the zone.
        col.date<OrderListRow>('createdAt', {
            label: trans('Placed'),
            sortable: true,
            sortKey: 'created_at',
        }),
    ];
}

/**
 * The reversals view's own column (ADR-0057 point 8): what the provider
 * took back and why, and money that arrived for an order that cannot take
 * it. Only that view renders it — on the ordinary list every cell would be
 * empty, and the status column already carries the reversed orders.
 */
export function reversalColumn(): ColumnDef<OrderListRow> {
    return col.custom<OrderListRow>('reversal', {
        label: trans('Reversal'),
        cell: (row) => {
            const entries: VNode[] = row.reversals.map((reversal) =>
                h('div', { class: 'flex flex-col gap-0.5' }, [
                    h('div', { class: 'flex flex-wrap items-baseline gap-2' }, [
                        h(
                            Badge,
                            {
                                variant:
                                    reversalVariants[reversal.status] ??
                                    'outline',
                            },
                            () =>
                                `${reversalKindLabel(reversal.kind)} · ${reversalStatusLabel(reversal.status)}`,
                        ),
                        h(
                            'span',
                            { class: 'tabular-nums' },
                            formatMoney(reversal.amount, reversal.currency),
                        ),
                    ]),
                    h(
                        'span',
                        { class: 'font-mono text-xs text-text-muted' },
                        reversal.providerReference,
                    ),
                    reversal.reasonCode
                        ? h(
                              'span',
                              { class: 'text-xs text-text-muted' },
                              reversal.reasonCode,
                          )
                        : null,
                    reversal.repayDueOn
                        ? h(
                              'span',
                              { class: 'text-xs text-text-muted' },
                              trans('owed again until :date', {
                                  date: reversal.repayDueOn,
                              }),
                          )
                        : null,
                ]),
            );

            const unapplied = row.unappliedPayment;

            if (unapplied) {
                entries.push(
                    h('div', { class: 'flex flex-col gap-0.5' }, [
                        h(
                            'div',
                            { class: 'flex flex-wrap items-baseline gap-2' },
                            [
                                h(Badge, { variant: 'outline' }, () =>
                                    trans('Unapplied payment'),
                                ),
                                h(
                                    'span',
                                    { class: 'tabular-nums' },
                                    formatMoney(
                                        unapplied.amount,
                                        unapplied.currency,
                                    ),
                                ),
                            ],
                        ),
                        h(
                            'span',
                            { class: 'text-xs text-text-muted' },
                            `${unapplied.provider} · ${trans('received :time', {
                                time:
                                    formatDateTime(unapplied.receivedAt) ||
                                    trans('unknown'),
                            })}`,
                        ),
                    ]),
                );
            }

            if (entries.length === 0) {
                return h('span', { class: 'text-text-muted' }, '—');
            }

            return h('div', { class: 'flex flex-col gap-2' }, entries);
        },
    });
}

/**
 * The awaiting-settlement view's columns (#359): what an operator needs to
 * chase a pending transfer or door payment, overdue first. The due day is a
 * calendar date, printed as one (a deadline that moves with the reader is a
 * bug). The event is not shown: Commerce holds no event name (ADR-0004), only
 * the id on the order.
 */
export function awaitingSettlementColumns(): ColumnDef<OrderListRow>[] {
    return [
        col.primary<OrderListRow>('reference', {
            label: trans('Order reference'),
            href: (row) => showOrder(row.id),
        }),
        col.custom<OrderListRow>('payerName', {
            label: trans('Buyer'),
            cell: (row) => h('span', {}, row.payerName ?? '—'),
        }),
        col.money<OrderListRow>('totalGross', {
            label: trans('Amount'),
            sortable: true,
            sortKey: 'total_gross',
            currency: (row) => row.currency,
        }),
        col.custom<OrderListRow>('pendingProvider', {
            label: trans('Provider'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'text-text-muted' },
                    row.pendingProviderLabel ?? '—',
                ),
        }),
        col.custom<OrderListRow>('settlementDueOn', {
            label: trans('Due'),
            sortable: true,
            sortKey: 'settlement_due_on',
            cell: (row) =>
                h(
                    'span',
                    { class: 'whitespace-nowrap' },
                    formatCalendarDate(row.settlementDueOn) || '—',
                ),
        }),
        col.custom<OrderListRow>('daysOverdue', {
            label: trans('Days overdue'),
            align: 'right',
            cell: (row) =>
                row.daysOverdue > 0
                    ? h(Badge, { variant: 'destructive' }, () =>
                          String(row.daysOverdue),
                      )
                    : h('span', { class: 'tabular-nums text-text-muted' }, '0'),
        }),
    ];
}

import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import type { BadgeVariants } from '@/components/ui/badge';
import { show as showRegistration } from '@/routes/admin/registrations';
import { paymentStatusLabel, registrationStatusLabel } from '../../lib/labels';

/**
 * One row of the operator console's registration list, and the columns that
 * render it.
 *
 * Extracted from `pages/admin/registrations/Index.vue` when D-REG-15's
 * reduce dialog was added: the page was already at the ~300-line limit
 * CLAUDE_extra sets, and a table whose cells are `h()` calls is the part of
 * it that is not markup at all. The page keeps the state and the handlers;
 * this file turns them into columns.
 */
export type RegistrationRow = {
    id: string;
    eventId: string;
    registrant: string;
    registrantEmail: string | null;
    organization: string | null;
    status: string;
    paymentStatus: string;
    submittedAt: string;
    approvable: boolean;
    /** How many units of the offer this act buys (Task 19). */
    quantity: number;
    /** Confirmed and above one unit — the only rows a reduction applies to. */
    reducible: boolean;
};

const statusVariants: Record<string, BadgeVariants['variant']> = {
    submitted: 'outline',
    approved: 'outline',
    confirmed: 'secondary',
    rejected: 'destructive',
    cancelled: 'outline',
};

/**
 * `isSelected`/`onToggle` drive the bulk-approval checkbox; `canReduce` is
 * the capability, so a reader without it never gets the button at all
 * (the route authorizes again regardless). `onReduce` opens the page's
 * dialog for that row.
 */
export function registrationColumns(options: {
    isSelected: (id: string) => boolean;
    onToggle: (id: string) => void;
    canReduce: boolean;
    onReduce: (row: RegistrationRow) => void;
}) {
    return [
        col.select<RegistrationRow>('select', {
            label: '',
            cell: (row) =>
                row.approvable
                    ? h('input', {
                          type: 'checkbox',
                          'aria-label': trans('Select :name', {
                              name: row.registrant,
                          }),
                          checked: options.isSelected(row.id),
                          onChange: () => options.onToggle(row.id),
                      })
                    : '',
        }),
        col.primary<RegistrationRow>('registrant', {
            label: trans('Registrant'),
            href: (row) => showRegistration(row.id),
            sub: (row) => row.registrantEmail,
        }),
        col.text<RegistrationRow>('organization', {
            label: trans('Organization'),
            muted: true,
        }),
        col.badge<RegistrationRow>('status', {
            label: trans('Status'),
            sortable: true,
            variant: (row) => statusVariants[row.status] ?? 'outline',
            text: (row) => registrationStatusLabel(row.status),
        }),
        col.text<RegistrationRow>('paymentStatus', {
            label: trans('Payment'),
            sortable: true,
            sortKey: 'payment_status',
            muted: true,
            text: (row) => paymentStatusLabel(row.paymentStatus),
        }),
        col.number<RegistrationRow>('quantity', { label: trans('Units') }),
        col.date<RegistrationRow>('submittedAt', {
            label: trans('Submitted'),
            sortable: true,
            sortKey: 'submitted_at',
        }),
        col.actions<RegistrationRow>(
            (row) =>
                options.canReduce && row.reducible
                    ? [
                          {
                              label: trans('Reduce'),
                              onSelect: () => options.onReduce(row),
                              inline: true,
                          },
                      ]
                    : [],
            {
                label: (row) =>
                    trans('More actions for :name', { name: row.registrant }),
            },
        ),
    ];
}

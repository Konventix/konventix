import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import { formatDate } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { edit as editCoupon } from '@/routes/admin/coupons';
import { couponStatusLabel } from '../../../lib/labels';

export type CouponRow = Konventix.Commerce.Data.CouponRowData;

/**
 * Sort-eligible columns must stay in sync with the allowlist in
 * `CouponAdminController::index()` (`name`, `starts_at`, `ends_at`, `updated_at`).
 */
export function couponColumns(): ColumnDef<CouponRow>[] {
    return [
        col.primary<CouponRow>('name', {
            label: trans('Name'),
            href: (row) => editCoupon(row.id),
            sortable: true,
            sub: (row) => row.summary,
        }),
        col.text<CouponRow>('brandName', {
            label: trans('Brand'),
            muted: true,
        }),
        col.custom<CouponRow>('targets', {
            label: trans('Applies to'),
            cell: (row) =>
                h('div', { class: 'flex flex-col text-sm' }, [
                    h('span', {}, row.targets),
                    row.audience
                        ? h(
                              'span',
                              { class: 'text-xs text-text-muted' },
                              trans('For: :events', { events: row.audience }),
                          )
                        : null,
                ]),
        }),
        col.custom<CouponRow>('validity', {
            label: trans('Valid'),
            sortable: true,
            sortKey: 'starts_at',
            cell: (row) =>
                h(
                    'span',
                    { class: 'whitespace-nowrap tabular-nums text-text-muted' },
                    row.endsAt
                        ? `${formatDate(row.startsAt)} – ${formatDate(row.endsAt)}`
                        : trans('from :date', {
                              date: formatDate(row.startsAt),
                          }),
                ),
        }),
        col.custom<CouponRow>('uses', {
            label: trans('Uses'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'tabular-nums' },
                    row.maxUses === null
                        ? String(row.uses)
                        : `${row.uses} / ${row.maxUses}`,
                ),
        }),
        col.custom<CouponRow>('discount', {
            label: trans('Discount granted'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'tabular-nums' },
                    formatMoney(row.discountGrossSpent, row.currency),
                ),
        }),
        col.badge<CouponRow>('status', {
            label: trans('Status'),
            variant: (row) =>
                row.status === 'active' ? 'secondary' : 'outline',
            text: (row) => couponStatusLabel(row.status),
        }),
    ];
}

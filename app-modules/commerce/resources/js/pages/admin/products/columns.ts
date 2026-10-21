import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import { formatMoney } from '@/lib/money';
import { edit as editProduct } from '@/routes/admin/products';
import { priceDisplayLabel } from '../../../lib/labels';

export type ProductRow = Konventix.Commerce.Data.ProductRowData;

/**
 * Sort-eligible columns must stay in sync with the allowlist in
 * `ProductAdminController::index()` (`name`, `published_at`, `updated_at`).
 */
export function productColumns(): ColumnDef<ProductRow>[] {
    return [
        col.primary<ProductRow>('name', {
            label: trans('Name'),
            href: (row) => editProduct(row.id),
            sortable: true,
            sub: (row) => row.slug,
        }),
        col.text<ProductRow>('brandName', {
            label: trans('Brand'),
            muted: true,
        }),
        col.text<ProductRow>('categoryName', {
            label: trans('Category'),
            muted: true,
        }),
        col.custom<ProductRow>('price', {
            label: trans('Price'),
            cell: (row) =>
                h('span', { class: 'tabular-nums' }, [
                    h('span', {}, formatMoney(row.unitAmountNet, null)),
                    h(
                        'span',
                        { class: 'ml-1 text-xs text-text-muted' },
                        priceDisplayLabel(row.priceDisplay),
                    ),
                ]),
        }),
        col.badge<ProductRow>('published', {
            label: trans('Status'),
            sortable: true,
            sortKey: 'published_at',
            variant: (row) => (row.published ? 'secondary' : 'outline'),
            text: (row) =>
                row.published ? trans('Published') : trans('Draft'),
        }),
        col.date<ProductRow>('updatedAt', {
            label: trans('Updated'),
            sortable: true,
            sortKey: 'updated_at',
        }),
    ];
}

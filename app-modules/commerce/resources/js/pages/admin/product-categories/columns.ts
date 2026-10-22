import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { col } from '@/components/admin/data-table';
import { edit as editCategory } from '@/routes/admin/product-categories';

export type CategoryRow = Konventix.Commerce.Data.ProductCategoryRowData;

/**
 * Sort-eligible columns must stay in sync with the allowlist in
 * `ProductCategoryAdminController::index()` (`position`, `name`,
 * `updated_at`).
 */
export function categoryColumns(): ColumnDef<CategoryRow>[] {
    return [
        col.primary<CategoryRow>('name', {
            label: trans('Name'),
            href: (row) => editCategory(row.id),
            sortable: true,
            sub: (row) => row.slug,
        }),
        col.text<CategoryRow>('brandName', {
            label: trans('Brand'),
            muted: true,
        }),
        col.number<CategoryRow>('position', {
            label: trans('Sort position'),
            sortable: true,
        }),
        col.number<CategoryRow>('productCount', {
            label: trans('Products'),
        }),
        col.date<CategoryRow>('defaultPreOrderDeadlineAt', {
            label: trans('Pre-order deadline'),
        }),
    ];
}

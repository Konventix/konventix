import { trans } from 'laravel-vue-i18n';
import { col } from '@/components/admin/data-table';
import { edit as editPage } from '@/routes/admin/pages';

export type PageRow = Konventix.Platform.Data.StaticPageRowData;

/**
 * Sort-eligible columns must stay in sync with the allowlist in
 * `StaticPageAdminController::index()` (`title`, `slug`, `published_at`,
 * `updated_at`).
 *
 * A function, not a constant: the headers are catalog lookups, and the
 * catalog is loaded after this module is imported (ADR-0068).
 */
export function pageColumns() {
    return [
        col.primary<PageRow>('title', {
            label: trans('Title'),
            href: (row) => editPage(row.id),
            sortable: true,
            sub: (row) => row.slug,
        }),
        col.text<PageRow>('slug', {
            label: trans('Slug'),
            muted: true,
            sortable: true,
            priority: 'low',
        }),
        col.text<PageRow>('brandName', {
            label: trans('Brand'),
            muted: true,
        }),
        col.badge<PageRow>('published', {
            label: trans('Status'),
            sortable: true,
            sortKey: 'published_at',
            variant: (row) => (row.published ? 'secondary' : 'outline'),
            text: (row) =>
                row.published ? trans('Published') : trans('Draft'),
        }),
        col.date<PageRow>('updatedAt', {
            label: trans('Updated'),
            sortable: true,
            sortKey: 'updated_at',
        }),
    ];
}

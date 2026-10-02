import { trans } from 'laravel-vue-i18n';
import { col } from '@/components/admin/data-table';
import { edit as editBrand } from '@/routes/admin/brands';
import { edit as editBrandTheme } from '@/routes/admin/brands/theme';

export type BrandRow = {
    id: string;
    name: string;
    slug: string;
    hosts: string[];
};

/**
 * Sort/search-eligible columns must stay in sync with the allowlist in
 * `BrandAdminController::index()` (`name`, `slug`).
 *
 * A function, not a constant: the headers are catalog lookups, and the
 * catalog is loaded after this module is imported (ADR-0068).
 */
export function brandColumns() {
    return [
        col.primary<BrandRow>('name', {
            label: trans('Name'),
            href: (row) => editBrand(row.id),
            sortable: true,
        }),
        col.text<BrandRow>('slug', {
            label: trans('Slug'),
            muted: true,
            sortable: true,
        }),
        col.text<BrandRow>('hosts', {
            label: trans('Hosts'),
            muted: true,
            text: (row) => row.hosts.join(', ') || '—',
        }),
        col.actions<BrandRow>(
            (row) => [
                {
                    label: trans('Theme'),
                    href: editBrandTheme(row.id),
                    inline: true,
                },
            ],
            {
                label: (row) =>
                    trans('More actions for :name', { name: row.name }),
            },
        ),
    ];
}

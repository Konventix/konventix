import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import { edit as editTemplate } from '@/routes/admin/messages/templates';

export type TemplateRow = Konventix.Messaging.Data.TemplateSummaryData;

/**
 * Sort-eligible columns must stay in sync with the allowlist in
 * `TemplateAdminController::index()` (`key`, `module`).
 *
 * A function, not a constant: the headers are catalog lookups, and the
 * catalog is loaded after this module is imported (ADR-0068).
 */
export function templateColumns(): ColumnDef<TemplateRow>[] {
    return [
        col.primary<TemplateRow>('key', {
            label: trans('Key'),
            href: (row) => editTemplate(row.key),
            sortable: true,
        }),
        col.text<TemplateRow>('module', {
            label: trans('Module'),
            muted: true,
            sortable: true,
        }),
        col.custom<TemplateRow>('locales', {
            label: trans('Locales'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'flex flex-wrap gap-1' },
                    row.locales.map((locale) =>
                        h(
                            Badge,
                            {
                                key: locale,
                                variant: row.overriddenLocales.includes(locale)
                                    ? 'default'
                                    : 'secondary',
                            },
                            () =>
                                row.overriddenLocales.includes(locale)
                                    ? trans(':locale · overridden', { locale })
                                    : locale,
                        ),
                    ),
                ),
        }),
    ];
}

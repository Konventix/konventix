import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { show as showSupportRequest } from '@/routes/admin/support/requests';
import { supportCategorySummary, supportStateLabel } from './supportConsole';

/**
 * One line of the console inbox and the columns that render it (design
 * §9.1), extracted from the page the way Registration's list is: a table
 * whose cells are `h()` calls is the part of an index page that is not
 * markup at all, and the page stays well under the size guideline without
 * it.
 *
 * The labels and colours live in `supportConsole.ts`, which imports
 * nothing — this file cannot be unit-tested because of the Wayfinder import
 * above (`.ai/rules/js.md`), and that is exactly why the decisions worth
 * testing are next door rather than here.
 */
export type SupportRequestRow = Konventix.Support.Data.SupportInboxRowData;

/**
 * How much somebody still owes, as a badge tone: a report nobody has opened
 * and one in hand are open work (outline), resolved is settled (secondary),
 * and a declined one is muted rather than dangerous.
 */
const stateVariants: Record<string, BadgeVariants['variant']> = {
    received: 'default',
    seen: 'outline',
    in_progress: 'outline',
    resolved: 'secondary',
    wont_fix: 'outline',
};

export function supportRequestColumns(): ColumnDef<SupportRequestRow>[] {
    return [
        // The detail has to be reachable by keyboard (WCAG 2.1.1).
        col.primary<SupportRequestRow>('reference', {
            label: trans('Reference'),
            href: (row) => showSupportRequest(row.id),
        }),
        col.text<SupportRequestRow>('categories', {
            label: trans('Categories'),
            muted: true,
            text: (row) => supportCategorySummary(row.categories),
        }),
        col.custom<SupportRequestRow>('state', {
            label: trans('State'),
            sortable: true,
            cell: (row) =>
                h('span', { class: 'flex flex-wrap items-center gap-1' }, [
                    h(
                        Badge,
                        { variant: stateVariants[row.state] ?? 'outline' },
                        () => supportStateLabel(row.state),
                    ),
                    row.isKnownIssue
                        ? h(
                              Badge,
                              {
                                  variant: 'outline',
                                  title: trans('Marked as a known issue'),
                              },
                              () => trans('Known'),
                          )
                        : null,
                ]),
        }),
        // "Console" for a report filed on the operator host, which has no
        // brand at all (ADR-0063) — resolved on the server so this cell never
        // has to know the rule.
        col.text<SupportRequestRow>('brandLabel', {
            label: trans('Brand'),
        }),
        col.text<SupportRequestRow>('release', {
            label: trans('Release'),
            muted: true,
            priority: 'low',
        }),
        // Masked, always. The unmasked address is behind
        // `support.view-reporter-contact` on the detail page and every view of
        // it is audited (§10.8) — a list cannot honestly do that a hundred
        // times per glance.
        col.text<SupportRequestRow>('reporterLabel', {
            label: trans('Reporter'),
            muted: true,
        }),
        col.date<SupportRequestRow>('createdAt', {
            label: trans('Received'),
            sortable: true,
            sortKey: 'created_at',
        }),
        // Named by the server through the platform user directory; an id
        // without a name is an account that has since been deleted.
        col.text<SupportRequestRow>('assignedToName', {
            label: trans('Assignee'),
            muted: true,
            priority: 'low',
            text: (row) =>
                row.assignedToUserId === null
                    ? trans('Unassigned')
                    : (row.assignedToName ?? trans('Deleted account')),
        }),
    ];
}

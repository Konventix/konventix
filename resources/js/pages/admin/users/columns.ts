import { trans } from 'laravel-vue-i18n';
import { col } from '@/components/admin/data-table';
import { personLabel } from '@/lib/personLabel';
import { edit as editUser } from '@/routes/admin/users';

export type UserRow = Konventix.Identity.Data.UserRowData;

/**
 * The account state (`Identity\Enums\AccountState`) as a reader sees it;
 * the raw value stays the fallback for a state added later.
 */
export function accountStateLabel(state: string): string {
    const labels: Record<string, string> = {
        active: trans('Active'),
        locked: trans('Account locked'),
        anonymized: trans('Anonymized'),
        merged: trans('Merged'),
    };

    return labels[state] ?? state;
}

/**
 * Sort/search-eligible columns must stay in sync with the allowlist in
 * `UserAdminController::index()` (`name`, `username`, `email`).
 *
 * A function, not a constant: the headers are catalog lookups, and the
 * catalog is loaded after this module is imported (ADR-0068).
 */
export function userColumns() {
    return [
        col.primary<UserRow>('name', {
            label: trans('Name'),
            href: (row) => editUser(row.id),
            sortable: true,
            sub: (row) => {
                if (row.undeliverable) {
                    return `${row.email} · ${trans('undeliverable')}`;
                }

                return row.verified
                    ? row.email
                    : `${row.email} · ${trans('unverified')}`;
            },
        }),
        col.text<UserRow>('username', {
            label: trans('Username'),
            muted: true,
            sortable: true,
            text: (row) => personLabel(null, row.username) || '—',
        }),
        col.text<UserRow>('email', {
            label: trans('Email'),
            muted: true,
            sortable: true,
            priority: 'low',
        }),
        col.badge<UserRow>('state', {
            label: trans('State'),
            variant: (row) =>
                row.state === 'active' ? 'secondary' : 'destructive',
            text: (row) => accountStateLabel(row.state),
        }),
        col.number<UserRow>('brandCount', { label: trans('Brands') }),
    ];
}

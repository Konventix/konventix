<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { RowActions } from '@/components/ui/row-actions';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import type { RowAction } from '@/lib/rowActions';
import { revoke } from '@/routes/admin/api-tokens';

type Row = Konventix.Extensibility.Data.ApiTokenRowData;

/** The token list with its row menu; the two dialogs live on the page. */
defineProps<{ tokens: Row[] }>();

const emit = defineEmits<{
    changeRoles: [row: Row];
    changeLimit: [row: Row];
}>();

const revokeForm = useForm({});

function revokeToken(row: Row): void {
    revokeForm.delete(revoke({ token: row.id }).url, {
        preserveScroll: true,
    });
}

/** Revoking is final, so it sits in the menu behind a confirmation. */
function tokenActions(row: Row): RowAction[] {
    return [
        {
            label: trans('Change roles'),
            ariaLabel: trans('Change roles of :token', { token: row.name }),
            inline: true,
            onSelect: () => emit('changeRoles', row),
        },
        {
            label: trans('Change money limit'),
            ariaLabel: trans('Change money limit of :token', {
                token: row.name,
            }),
            onSelect: () => emit('changeLimit', row),
        },
        {
            label: trans('Revoke'),
            destructive: true,
            confirm: {
                title: trans('Revoke :token', { token: row.name }),
                body: trans(
                    'Every system using this token is refused with its next request. This cannot be undone.',
                ),
                confirmLabel: trans('Revoke'),
            },
            onSelect: () => revokeToken(row),
        },
    ];
}

function statusClass(status: Row['status']): string {
    return status === 'active'
        ? 'text-success'
        : status === 'revoked'
          ? 'text-danger'
          : 'text-text-muted';
}

function statusLabel(status: Row['status']): string {
    return status === 'active'
        ? trans('Active')
        : status === 'revoked'
          ? trans('Revoked')
          : trans('Expired');
}
</script>

<template>
    <p
        v-if="tokens.length === 0"
        class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
        data-test="tokens-empty"
    >
        {{ $t('No tokens yet.') }}
    </p>

    <Table v-else sticky-first data-test="tokens-table">
        <TableHeader>
            <TableRow>
                <TableHead>{{ $t('Name') }}</TableHead>
                <TableHead>{{ $t('Issued by') }}</TableHead>
                <TableHead>{{ $t('Roles') }}</TableHead>
                <TableHead>{{ $t('Money limit') }}</TableHead>
                <TableHead>{{ $t('Created') }}</TableHead>
                <TableHead>{{ $t('Expires') }}</TableHead>
                <TableHead>{{ $t('Last used') }}</TableHead>
                <TableHead>{{ $t('Status') }}</TableHead>
                <TableHead align="right">
                    <span class="sr-only">{{ $t('Actions') }}</span>
                </TableHead>
            </TableRow>
        </TableHeader>
        <TableBody>
            <TableRow v-for="row in tokens" :key="row.id">
                <TableCell class="font-medium">{{ row.name }}</TableCell>
                <TableCell>{{ row.issuedBy ?? '—' }}</TableCell>
                <TableCell>
                    {{ row.roles.length ? row.roles.join(', ') : '—' }}
                </TableCell>
                <TableCell class="whitespace-nowrap" data-test="money-limit">
                    {{
                        $t(':used of :limit used in 24 hours', {
                            used: formatMoney(row.moneyUsed, 'EUR'),
                            limit: formatMoney(row.moneyLimit, 'EUR'),
                        })
                    }}
                </TableCell>
                <TableCell class="whitespace-nowrap">
                    {{ formatDateTime(row.createdAt) }}
                </TableCell>
                <TableCell class="whitespace-nowrap">
                    {{
                        row.expiresAt === null
                            ? $t('Never')
                            : formatDateTime(row.expiresAt)
                    }}
                </TableCell>
                <TableCell class="whitespace-nowrap">
                    {{
                        row.lastUsedAt === null
                            ? $t('Never used')
                            : formatDateTime(row.lastUsedAt)
                    }}
                </TableCell>
                <TableCell :class="statusClass(row.status)">
                    {{ statusLabel(row.status) }}
                </TableCell>
                <TableCell align="right">
                    <RowActions
                        v-if="row.status !== 'revoked'"
                        :actions="tokenActions(row)"
                        :label="
                            $t('More actions for :name', { name: row.name })
                        "
                    />
                </TableCell>
            </TableRow>
        </TableBody>
    </Table>
</template>

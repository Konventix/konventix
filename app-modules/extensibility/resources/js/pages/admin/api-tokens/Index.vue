<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { RowActions } from '@/components/ui/row-actions';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDate, formatDateTime, toInstant } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import type { RowAction } from '@/lib/rowActions';
import { revoke, store } from '@/routes/admin/api-tokens';
import TokenMoneyLimitDialog from '../../../components/TokenMoneyLimitDialog.vue';
import TokenRolesDialog from '../../../components/TokenRolesDialog.vue';

type Row = Konventix.Extensibility.Data.ApiTokenRowData;
type RoleOption = Konventix.Extensibility.Data.ApiTokenRoleOptionData;

/**
 * Settings → API tokens (ADR-0073). A token is its own principal holding
 * operator-scope roles; the secret reaches this page once, in `issuedSecret`,
 * and a reload drops it. The list never carries a hash.
 */
defineProps<{
    tokens: Row[];
    roles: RoleOption[];
    issuedSecret: string | null;
    defaultExpiresAt: string;
}>();

/** Local calendar day: a date picked for today still ends in the future (23:59). */
const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000)
    .toISOString()
    .slice(0, 10);

const copied = ref(false);
const changing = ref<Row | null>(null);
const limiting = ref<Row | null>(null);

const form = useForm<{
    name: string;
    roleIds: string[];
    expiry: 'default' | 'date' | 'never';
    date: string;
    moneyLimit: string;
}>({ name: '', roleIds: [], expiry: 'default', date: '', moneyLimit: '0' });

const revokeForm = useForm({});

function toggle(
    list: string[],
    id: string,
    on: boolean | 'indeterminate',
): void {
    const at = list.indexOf(id);

    if (on === true && at === -1) {
        list.push(id);
    } else if (on !== true && at !== -1) {
        list.splice(at, 1);
    }
}

function submit(): void {
    form.transform((data) => ({
        name: data.name,
        roleIds: data.roleIds,
        moneyLimit: data.moneyLimit,
        neverExpires: data.expiry === 'never',
        expiresAt:
            data.expiry === 'date' && data.date !== ''
                ? toInstant(`${data.date}T23:59`)
                : null,
    })).post(store().url, {
        preserveScroll: true,
        onSuccess: () => {
            copied.value = false;
            form.reset();
        },
    });
}

function openRoles(row: Row): void {
    changing.value = row;
}

function openLimit(row: Row): void {
    limiting.value = row;
}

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
            onSelect: () => openRoles(row),
        },
        {
            label: trans('Change money limit'),
            ariaLabel: trans('Change money limit of :token', {
                token: row.name,
            }),
            onSelect: () => openLimit(row),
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

/** Drops the secret from the page as well as from the screen. */
function dismissSecret(): void {
    router.reload({ only: ['issuedSecret'] });
}

async function copySecret(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = true;
    } catch {
        copied.value = false;
    }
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
    <Head :title="$t('API tokens')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('API tokens')"
            :description="
                $t(
                    'Tokens let other systems work with this instance through the API. A token holds roles and can do exactly what they allow.',
                )
            "
        />

        <Card v-if="issuedSecret" data-test="issued-secret">
            <CardHeader>
                <CardTitle>{{ $t('Your new token') }}</CardTitle>
            </CardHeader>
            <CardContent class="grid max-w-3xl gap-3">
                <p class="text-sm text-warning" role="status">
                    {{ $t('This secret is shown once. Store it now.') }}
                </p>
                <Input
                    :model-value="issuedSecret"
                    readonly
                    :aria-label="$t('Token secret')"
                    class="font-mono text-xs"
                    @focus="($event.target as HTMLInputElement).select()"
                />
                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        @click="copySecret(issuedSecret)"
                    >
                        <component :is="copied ? Check : Copy" class="size-4" />
                        {{ copied ? $t('Copied') : $t('Copy') }}
                    </Button>
                    <Button type="button" @click="dismissSecret">
                        {{ $t('Done') }}
                    </Button>
                </div>
            </CardContent>
        </Card>

        <form class="grid max-w-3xl gap-6" @submit.prevent="submit">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Issue a token') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4">
                    <div class="grid gap-2">
                        <Label for="token-name">{{ $t('Name') }}</Label>
                        <Input
                            id="token-name"
                            v-model="form.name"
                            maxlength="120"
                            required
                        />
                        <InputError :message="form.errors.name" />
                    </div>

                    <fieldset class="grid gap-2">
                        <legend class="text-sm font-medium">
                            {{ $t('Roles') }}
                        </legend>
                        <p
                            v-if="roles.length === 0"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'You hold no operator-wide role, so you cannot hand any to a token.',
                                )
                            }}
                        </p>
                        <div
                            v-for="role in roles"
                            :key="role.id"
                            class="flex items-center gap-3"
                        >
                            <Checkbox
                                :id="`role-${role.id}`"
                                :model-value="form.roleIds.includes(role.id)"
                                @update:model-value="
                                    (on) => toggle(form.roleIds, role.id, on)
                                "
                            />
                            <Label :for="`role-${role.id}`">{{
                                role.name
                            }}</Label>
                        </div>
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'You can only hand out roles you hold yourself.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.roleIds" />
                    </fieldset>

                    <div class="grid gap-2">
                        <Label for="token-money-limit">{{
                            $t('Money limit per 24 hours (EUR)')
                        }}</Label>
                        <Input
                            id="token-money-limit"
                            v-model="form.moneyLimit"
                            inputmode="decimal"
                            class="w-44"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'How much money the token may send back (refunds) within any 24 hours. 0 means none: the token moves no money until you set a limit.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.moneyLimit" />
                    </div>

                    <fieldset class="grid gap-2">
                        <legend class="text-sm font-medium">
                            {{ $t('Valid for') }}
                        </legend>
                        <label class="flex items-center gap-2 text-sm">
                            <input
                                v-model="form.expiry"
                                type="radio"
                                value="default"
                            />
                            {{
                                $t('30 days (until :date)', {
                                    date: formatDate(defaultExpiresAt),
                                })
                            }}
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input
                                v-model="form.expiry"
                                type="radio"
                                value="date"
                            />
                            {{ $t('Until a date') }}
                            <Input
                                v-model="form.date"
                                type="date"
                                class="w-44"
                                :min="today"
                                :required="form.expiry === 'date'"
                                :disabled="form.expiry !== 'date'"
                                :aria-label="$t('Expiry date')"
                            />
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input
                                v-model="form.expiry"
                                type="radio"
                                value="never"
                            />
                            {{ $t('Never') }}
                        </label>
                        <p
                            class="text-xs text-warning"
                            role="status"
                            data-test="never-warning"
                        >
                            <template v-if="form.expiry === 'never'">
                                {{
                                    $t(
                                        'The token stays valid until someone revokes it.',
                                    )
                                }}
                            </template>
                        </p>
                        <InputError
                            :message="
                                (form.errors as Record<string, string>)
                                    .expiresAt
                            "
                        />
                    </fieldset>
                </CardContent>
            </Card>

            <div>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Issue token') }}
                </Button>
            </div>
        </form>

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
                    <TableCell
                        class="whitespace-nowrap"
                        data-test="money-limit"
                    >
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

        <TokenMoneyLimitDialog :row="limiting" @close="limiting = null" />
        <TokenRolesDialog
            :row="changing"
            :roles="roles"
            @close="changing = null"
        />
    </div>
</template>

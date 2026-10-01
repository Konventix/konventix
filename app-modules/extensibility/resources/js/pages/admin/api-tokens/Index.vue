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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDate, formatDateTime, toInstant } from '@/lib/datetime';
import { revoke, roles as rolesRoute, store } from '@/routes/admin/api-tokens';

type Row = Konventix.Extensibility.Data.ApiTokenRowData;
type RoleOption = { id: string; name: string };

/**
 * Settings → API tokens (ADR-0073). A token is its own principal holding
 * operator-scope roles; the secret reaches this page once, in `issuedSecret`,
 * and a reload drops it. The list never carries a hash.
 */
const props = defineProps<{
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
const revoking = ref<Row | null>(null);

const form = useForm<{
    name: string;
    roleIds: string[];
    expiry: 'default' | 'date' | 'never';
    date: string;
}>({ name: '', roleIds: [], expiry: 'default', date: '' });

const rolesForm = useForm<{ roleIds: string[] }>({ roleIds: [] });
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

/** Roles on the token that the viewer cannot hand out: shown, kept, not editable. */
function unheldRoles(row: Row): { id: string; name: string }[] {
    const held = new Set(props.roles.map((role) => role.id));

    return row.roleIds
        .map((id, at) => ({ id, name: row.roles[at] }))
        .filter((role) => !held.has(role.id));
}

function openRoles(row: Row): void {
    rolesForm.clearErrors();
    rolesForm.roleIds = [...row.roleIds];
    changing.value = row;
}

function saveRoles(): void {
    if (changing.value === null) {
        return;
    }

    rolesForm.put(rolesRoute({ token: changing.value.id }).url, {
        preserveScroll: true,
        onSuccess: () => {
            changing.value = null;
        },
    });
}

function confirmRevoke(): void {
    if (revoking.value === null) {
        return;
    }

    revokeForm.delete(revoke({ token: revoking.value.id }).url, {
        preserveScroll: true,
        onSuccess: () => {
            revoking.value = null;
        },
    });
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

        <div v-else class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-left text-sm" data-test="tokens-table">
                <thead class="bg-subtle text-text-muted">
                    <tr>
                        <th scope="col" class="px-3 py-2">{{ $t('Name') }}</th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Issued by') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Roles') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Created') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Expires') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Last used') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Status') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in tokens"
                        :key="row.id"
                        class="border-t border-border"
                    >
                        <th scope="row" class="px-3 py-2 font-medium">
                            {{ row.name }}
                        </th>
                        <td class="px-3 py-2">{{ row.issuedBy ?? '—' }}</td>
                        <td class="px-3 py-2">
                            {{ row.roles.length ? row.roles.join(', ') : '—' }}
                        </td>
                        <td class="px-3 py-2">
                            {{ formatDateTime(row.createdAt) }}
                        </td>
                        <td class="px-3 py-2">
                            {{
                                row.expiresAt === null
                                    ? $t('Never')
                                    : formatDateTime(row.expiresAt)
                            }}
                        </td>
                        <td class="px-3 py-2">
                            {{
                                row.lastUsedAt === null
                                    ? $t('Never used')
                                    : formatDateTime(row.lastUsedAt)
                            }}
                        </td>
                        <td class="px-3 py-2" :class="statusClass(row.status)">
                            {{ statusLabel(row.status) }}
                        </td>
                        <td class="px-3 py-2 text-right">
                            <div
                                v-if="row.status !== 'revoked'"
                                class="flex justify-end gap-2"
                            >
                                <Button
                                    variant="outline"
                                    size="sm"
                                    @click="openRoles(row)"
                                >
                                    {{ $t('Change roles') }}
                                    <span class="sr-only">{{ row.name }}</span>
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    @click="revoking = row"
                                >
                                    {{ $t('Revoke') }}
                                    <span class="sr-only">{{ row.name }}</span>
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Dialog
            :open="changing !== null"
            @update:open="(open: boolean) => !open && (changing = null)"
        >
            <DialogContent v-if="changing">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('Roles of :token', { token: changing.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'The token acts with exactly these roles from its next request.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <div class="grid gap-2">
                    <div
                        v-for="role in roles"
                        :key="role.id"
                        class="flex items-center gap-3"
                    >
                        <Checkbox
                            :id="`change-role-${role.id}`"
                            :model-value="rolesForm.roleIds.includes(role.id)"
                            @update:model-value="
                                (on) => toggle(rolesForm.roleIds, role.id, on)
                            "
                        />
                        <Label :for="`change-role-${role.id}`">{{
                            role.name
                        }}</Label>
                    </div>
                    <div
                        v-for="role in unheldRoles(changing)"
                        :key="role.id"
                        class="flex items-center gap-3"
                    >
                        <Checkbox
                            :id="`kept-role-${role.id}`"
                            :model-value="true"
                            disabled
                        />
                        <Label :for="`kept-role-${role.id}`">{{
                            role.name
                        }}</Label>
                    </div>
                    <p
                        v-if="unheldRoles(changing).length > 0"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Roles you do not hold yourself stay on the token; only someone who holds them can change them.',
                            )
                        }}
                    </p>
                    <InputError :message="rolesForm.errors.roleIds" />
                </div>
                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        :disabled="rolesForm.processing"
                        @click="changing = null"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="button"
                        :disabled="rolesForm.processing"
                        @click="saveRoles"
                    >
                        {{ $t('Save changes') }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="revoking !== null"
            @update:open="(open: boolean) => !open && (revoking = null)"
        >
            <DialogContent v-if="revoking">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('Revoke :token', { token: revoking.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'Every system using this token is refused with its next request. This cannot be undone.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        :disabled="revokeForm.processing"
                        @click="revoking = null"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        :disabled="revokeForm.processing"
                        @click="confirmRevoke"
                    >
                        {{ $t('Revoke') }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>

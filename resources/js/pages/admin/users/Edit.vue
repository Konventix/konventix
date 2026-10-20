<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { Lock, LockOpen } from '@lucide/vue';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import ConsoleOidcIdentityCard from '@/components/admin/ConsoleOidcIdentityCard.vue';
import MergeAccountsCard from '@/components/admin/MergeAccountsCard.vue';
import UndeliverableEmailCard from '@/components/admin/UndeliverableEmailCard.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import { undeliverableReasonLabel } from '@/lib/undeliverableReason';
import {
    edit as editUser,
    lock as lockUser,
    unlock as unlockUser,
    update as updateUser,
} from '@/routes/admin/users';
import { accountStateLabel } from './columns';

/**
 * One account, operator-wide (ADR-0016): profile fields, account state
 * with lock/unlock, and the brands and roles this person touches. A lock
 * takes effect at the next login attempt — sessions are not revoked here.
 *
 * `mergedInto`/`mergedAccounts` are #81's account-merge trail: which
 * account absorbed this one, if any, and which accounts this one has
 * absorbed. The merge itself lives in `MergeAccountsCard` (#285).
 */
type Props = {
    user: {
        id: string;
        name: string;
        email: string;
        /** ADR-0068 §4: null follows the brand's language. */
        locale: string | null;
        timezone: string | null;
        state: string;
        verified: boolean;
        emailUndeliverableAt: string | null;
        emailUndeliverableReason: string | null;
        twoFactor: boolean;
        createdAt: string | null;
        mergedInto: { id: string; email: string } | null;
    };
    memberships: { brand: string; firstSeenAt: string }[];
    roles: { name: string; brand: string }[];
    mergedAccounts: { id: string; email: string; mergedAt: string | null }[];
    /** #285: the merge card is only for operators who may merge (`ManageUsers`). */
    canMerge: boolean;
    /** #529: mark/unmark and the address change need `ManageUsers`. */
    canManage: boolean;
    /** #534: the console single sign-on identity, read-only. */
    consoleOidc: Konventix.Identity.Data.ConsoleOidcIdentityData | null;
    /** #534: "Verbindung lösen" needs `identity.manage-console-sso`. */
    canManageConsoleSso: boolean;
    mergePreview: Konventix.Identity.Data.AccountMergeReportData | null;
    mergeResult: Konventix.Identity.Data.AccountMergeReportData | null;
};

const props = defineProps<Props>();

const form = useForm({
    name: props.user.name,
    email: props.user.email,
    // '' is "Default" — a select has no null, and `UpdateUserAccount`
    // stores it as null again.
    locale: props.user.locale ?? '',
    timezone: props.user.timezone ?? '',
    markVerified: false,
});

const emailChanged = computed(() => form.email !== props.user.email);

const page = usePage();

const lockForm = useForm({ reason: '' });

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.put(updateUser(props.user.id).url, {
        preserveScroll: true,
        onSuccess: () => form.reset('markVerified'),
    });
}

function submitLock(): void {
    lockForm.post(lockUser(props.user.id).url, {
        preserveScroll: true,
        onSuccess: () => lockForm.reset(),
    });
}

function submitUnlock(): void {
    lockForm.post(unlockUser(props.user.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="user.name" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="user.name"
            :description="
                $t('Account since :date', {
                    date: user.createdAt ?? $t('unknown'),
                })
            "
        >
            <Badge
                :variant="
                    user.state === 'locked' || user.state === 'merged'
                        ? 'destructive'
                        : 'secondary'
                "
            >
                {{ accountStateLabel(user.state) }}
            </Badge>
            <Badge v-if="user.verified" variant="secondary">{{
                $t('Email verified')
            }}</Badge>
            <Badge v-if="user.emailUndeliverableAt" variant="destructive">{{
                $t('Email undeliverable since :date (:reason)', {
                    date: formatDateTime(user.emailUndeliverableAt),
                    reason: undeliverableReasonLabel(
                        user.emailUndeliverableReason,
                    ),
                })
            }}</Badge>
            <Badge v-if="user.twoFactor" variant="secondary">{{ '2FA' }}</Badge>
        </AdminPageHeader>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Profile') }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <form class="flex flex-col gap-4" @submit.prevent="submit">
                        <div class="grid gap-2">
                            <Label for="user-name">{{ $t('Name') }}</Label>
                            <Input id="user-name" v-model="form.name" />
                            <InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="user-email">{{ $t('Email') }}</Label>
                            <Input
                                id="user-email"
                                v-model="form.email"
                                type="email"
                            />
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        'Changing the address sends a confirmation link to the new address. Tick the box below if the person has already confirmed it.',
                                    )
                                }}
                            </p>
                            <div
                                v-if="emailChanged"
                                class="flex items-center gap-2"
                            >
                                <Checkbox
                                    id="user-mark-verified"
                                    :model-value="form.markVerified"
                                    @update:model-value="
                                        (value: boolean | 'indeterminate') =>
                                            (form.markVerified = value === true)
                                    "
                                />
                                <Label
                                    for="user-mark-verified"
                                    class="font-normal"
                                    >{{
                                        $t('Mark the new address as confirmed')
                                    }}</Label
                                >
                            </div>
                            <InputError :message="form.errors.email" />
                        </div>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="user-locale">{{
                                    $t('Language')
                                }}</Label>
                                <NativeSelect
                                    id="user-locale"
                                    v-model="form.locale"
                                >
                                    <option value="">
                                        {{ $t('Default (follows the brand)') }}
                                    </option>
                                    <option
                                        v-for="option in page.props.locales"
                                        :key="option.code"
                                        :value="option.code"
                                    >
                                        {{ option.name }}
                                    </option>
                                </NativeSelect>
                                <InputError :message="form.errors.locale" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="user-timezone">{{
                                    $t('Timezone')
                                }}</Label>
                                <Input
                                    id="user-timezone"
                                    v-model="form.timezone"
                                    :placeholder="'Europe/Berlin'"
                                    aria-describedby="user-timezone-hint user-timezone-error"
                                />
                                <p
                                    id="user-timezone-hint"
                                    class="text-xs text-text-muted"
                                >
                                    {{
                                        $t(
                                            "Leave empty to show this account every timestamp on its own browser's clock.",
                                        )
                                    }}
                                </p>
                                <InputError
                                    id="user-timezone-error"
                                    :message="form.errors.timezone"
                                />
                            </div>
                        </div>
                        <div class="flex items-center gap-3">
                            <Button type="submit" :disabled="form.processing">
                                {{ $t('Save account') }}
                            </Button>
                            <span
                                v-if="form.isDirty"
                                role="status"
                                class="text-sm text-warning"
                            >
                                {{ $t('Unsaved changes') }}
                            </span>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div class="flex flex-col gap-6">
                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Account state') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <template v-if="user.state === 'merged'">
                            <p class="text-sm text-text-muted">
                                {{
                                    $t(
                                        'This account was merged into another one — signing in with it no longer works.',
                                    )
                                }}
                            </p>
                            <Button
                                v-if="user.mergedInto"
                                as-child
                                variant="outline"
                                class="self-start"
                            >
                                <a :href="editUser(user.mergedInto.id).url">
                                    {{
                                        $t('Go to :email', {
                                            email: user.mergedInto.email,
                                        })
                                    }}
                                </a>
                            </Button>
                        </template>
                        <template v-else-if="user.state !== 'locked'">
                            <p class="text-sm text-text-muted">
                                {{
                                    $t(
                                        'Locking refuses the next login attempt. Existing sessions are not revoked here.',
                                    )
                                }}
                            </p>
                            <form
                                class="flex flex-col gap-3"
                                @submit.prevent="submitLock"
                            >
                                <div class="grid gap-2">
                                    <Label for="lock-reason">{{
                                        $t('Reason')
                                    }}</Label>
                                    <Input
                                        id="lock-reason"
                                        v-model="lockForm.reason"
                                        :placeholder="
                                            $t(
                                                'Why this account is being locked',
                                            )
                                        "
                                    />
                                    <InputError
                                        :message="lockForm.errors.reason"
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    variant="destructive"
                                    class="self-start"
                                    :disabled="lockForm.processing"
                                >
                                    <Lock class="size-4" />
                                    {{ $t('Lock account') }}
                                </Button>
                            </form>
                        </template>
                        <template v-else>
                            <p class="text-sm text-text-muted">
                                {{
                                    $t(
                                        'This account is locked — logins are refused.',
                                    )
                                }}
                            </p>
                            <Button
                                variant="outline"
                                class="self-start"
                                :disabled="lockForm.processing"
                                @click="submitUnlock"
                            >
                                <LockOpen class="size-4" />
                                {{ $t('Unlock account') }}
                            </Button>
                        </template>
                    </CardContent>
                </Card>

                <UndeliverableEmailCard
                    v-if="
                        user.state !== 'merged' &&
                        (canManage || user.emailUndeliverableAt)
                    "
                    :user-id="user.id"
                    :undeliverable-at="user.emailUndeliverableAt"
                    :undeliverable-reason="user.emailUndeliverableReason"
                    :can-manage="canManage"
                />
                <ConsoleOidcIdentityCard
                    v-if="consoleOidc"
                    :user-id="user.id"
                    :identity="consoleOidc"
                    :can-manage="canManageConsoleSso"
                />
                <MergeAccountsCard
                    v-if="user.state !== 'merged' && canMerge"
                    :user-id="user.id"
                    :preview="mergePreview"
                    :result="mergeResult"
                />

                <Card v-if="mergedAccounts.length > 0">
                    <CardHeader>
                        <CardTitle>{{
                            $t('Accounts merged into this one')
                        }}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ul class="flex flex-col gap-1 text-sm">
                            <li
                                v-for="merged in mergedAccounts"
                                :key="merged.id"
                                class="flex justify-between"
                            >
                                <span>{{ merged.email }}</span>
                                <span
                                    v-if="merged.mergedAt"
                                    class="text-text-muted"
                                >
                                    {{ formatDateTime(merged.mergedAt) }}
                                </span>
                            </li>
                        </ul>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Brands & roles') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div>
                            <span class="text-xs font-medium text-text-muted">{{
                                $t('Member of')
                            }}</span>
                            <p
                                v-if="memberships.length === 0"
                                class="text-sm text-text-muted"
                            >
                                {{ $t('No brand memberships recorded yet.') }}
                            </p>
                            <ul v-else class="mt-1 flex flex-col gap-1 text-sm">
                                <li
                                    v-for="membership in memberships"
                                    :key="membership.brand"
                                    class="flex justify-between"
                                >
                                    <span>{{ membership.brand }}</span>
                                    <span class="text-text-muted">
                                        {{
                                            $t('since :date', {
                                                date: formatCalendarDate(
                                                    membership.firstSeenAt,
                                                ),
                                            })
                                        }}
                                    </span>
                                </li>
                            </ul>
                        </div>
                        <div>
                            <span class="text-xs font-medium text-text-muted">{{
                                $t('Roles')
                            }}</span>
                            <p
                                v-if="roles.length === 0"
                                class="text-sm text-text-muted"
                            >
                                {{
                                    $t(
                                        'No roles — assign them on the Roles page.',
                                    )
                                }}
                            </p>
                            <div v-else class="mt-1 flex flex-wrap gap-2">
                                <Badge
                                    v-for="role in roles"
                                    :key="`${role.brand}-${role.name}`"
                                    variant="secondary"
                                >
                                    {{ role.name }} · {{ role.brand }}
                                </Badge>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </div>
    </div>
</template>

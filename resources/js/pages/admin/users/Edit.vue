<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import ConsoleOidcIdentityCard from '@/components/admin/ConsoleOidcIdentityCard.vue';
import MergeAccountsCard from '@/components/admin/MergeAccountsCard.vue';
import UndeliverableEmailCard from '@/components/admin/UndeliverableEmailCard.vue';
import UserAccountActionsCard from '@/components/admin/users/UserAccountActionsCard.vue';
import UserAccountStateCard from '@/components/admin/users/UserAccountStateCard.vue';
import UserBrandsRolesCard from '@/components/admin/users/UserBrandsRolesCard.vue';
import UserFootprintCard from '@/components/admin/users/UserFootprintCard.vue';
import UserLinkedAccountsCard from '@/components/admin/users/UserLinkedAccountsCard.vue';
import UserProfileCard from '@/components/admin/users/UserProfileCard.vue';
import UserSecurityCard from '@/components/admin/users/UserSecurityCard.vue';
import UserSettingsCard from '@/components/admin/users/UserSettingsCard.vue';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatDateTime } from '@/lib/datetime';
import { undeliverableReasonLabel } from '@/lib/undeliverableReason';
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
const props = defineProps<{
    user: Konventix.Identity.Data.UserEditData;
    /** #800: what the person set, how they sign in, what is linked and what they did. */
    details: Konventix.Identity.Data.UserAccountDetailData;
    /** #800: which of the account's operations this viewer may run. */
    abilities: Konventix.Identity.Data.UserAccountAbilitiesData;
    memberships: Konventix.Identity.Data.UserMembershipLineData[];
    roles: Konventix.Identity.Data.UserRoleLineData[];
    /** #800: what this viewer may give the person, and whether they hold `platform.manage-roles`. */
    roleOptions: Konventix.Identity.Data.UserRoleOptionData[];
    canManageRoles: boolean;
    mergedAccounts: Konventix.Identity.Data.UserMergedAccountData[];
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
}>();

const form = useForm({
    name: props.user.name,
    email: props.user.email,
    // '' is "Default" — a select has no null, and `UpdateUserAccount`
    // stores it as null again.
    locale: props.user.locale ?? '',
    timezone: props.user.timezone ?? '',
    markVerified: false,
});

useUnsavedChanges(() => form.isDirty);
</script>

<template>
    <Head :title="user.name" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="user.name"
            :description="
                [
                    user.username ? `@${user.username}` : null,
                    $t('Account since :date', {
                        date: user.createdAt ?? $t('unknown'),
                    }),
                ]
                    .filter(Boolean)
                    .join(' · ')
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
            <div class="flex flex-col gap-6">
                <UserProfileCard :form="form" :user="user" />
                <UserSettingsCard
                    :user-id="user.id"
                    :profile="details.profile"
                    :settings="details.settings"
                    :can-edit="abilities.editProfile"
                />
                <UserSecurityCard
                    :user-id="user.id"
                    :security="details.security"
                    :abilities="abilities"
                />
                <UserLinkedAccountsCard
                    :user-id="user.id"
                    :accounts="details.linkedAccounts"
                    :can-unlink="abilities.unlinkSocialAccount"
                />
            </div>

            <div class="flex flex-col gap-6">
                <UserAccountStateCard :user="user" />

                <UserAccountActionsCard
                    v-if="user.state !== 'merged'"
                    :user="user"
                    :abilities="abilities"
                    :can-merge="canMerge"
                />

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

                <UserBrandsRolesCard
                    :user-id="user.id"
                    :memberships="memberships"
                    :roles="roles"
                    :can-manage-roles="canManageRoles"
                    :role-options="roleOptions"
                />
                <UserFootprintCard
                    :lines="details.footprint"
                    :username="user.username"
                />
            </div>
        </div>
    </div>
</template>

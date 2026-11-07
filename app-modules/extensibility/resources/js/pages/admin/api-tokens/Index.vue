<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import ApiTokenIssueForm from '../../../components/admin/ApiTokenIssueForm.vue';
import ApiTokenSecretCard from '../../../components/admin/ApiTokenSecretCard.vue';
import ApiTokensTable from '../../../components/admin/ApiTokensTable.vue';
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

const copied = ref(false);
const changing = ref<Row | null>(null);
const limiting = ref<Row | null>(null);

function openRoles(row: Row): void {
    changing.value = row;
}

function openLimit(row: Row): void {
    limiting.value = row;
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

        <ApiTokenSecretCard
            v-if="issuedSecret"
            v-model:copied="copied"
            :secret="issuedSecret"
        />

        <ApiTokenIssueForm
            :roles="roles"
            :default-expires-at="defaultExpiresAt"
            @issued="copied = false"
        />

        <ApiTokensTable
            :tokens="tokens"
            @change-roles="openRoles"
            @change-limit="openLimit"
        />

        <TokenMoneyLimitDialog :row="limiting" @close="limiting = null" />
        <TokenRolesDialog
            :row="changing"
            :roles="roles"
            @close="changing = null"
        />
    </div>
</template>

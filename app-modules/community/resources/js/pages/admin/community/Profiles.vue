<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import { formatDateTime } from '@/lib/datetime';
import type { RowAction } from '@/lib/rowActions';
import {
    index as profilesIndex,
    unhide,
} from '@/routes/admin/community/profiles';

/**
 * The profiles a moderator blocked (#110): the person, why, since when, and
 * the way back. Console copy.
 */
type Row = Konventix.Community.Data.HiddenProfileData;

interface Paginated {
    data: Row[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{ profiles: Paginated }>();

const pagination = computed(() => ({
    currentPage: props.profiles.current_page,
    lastPage: props.profiles.last_page,
    total: props.profiles.total,
    from: props.profiles.from,
    to: props.profiles.to,
}));

function setPage(page: number): void {
    router.get(profilesIndex().url, { page }, { preserveScroll: true });
}

function actionsFor(row: Row): RowAction[] {
    return [
        {
            label: trans('Unblock'),
            ariaLabel: trans('Unblock :name', { name: `@${row.username}` }),
            inline: true,
            onSelect: () =>
                router.delete(unhide([row.brandId, row.id]).url, {
                    preserveScroll: true,
                }),
        },
    ];
}

const columns = computed<ColumnDef<Row>[]>(() => [
    col.primary<Row>('username', {
        label: trans('Profile'),
        href: () => null,
        sub: (row) => row.displayName,
    }),
    col.text<Row>('brandName', { label: trans('Brand'), muted: true }),
    col.text<Row>('hiddenReason', { label: trans('Reason'), muted: true }),
    col.custom<Row>('hiddenAt', {
        label: trans('Since'),
        cell: (row) => formatDateTime(row.hiddenAt),
    }),
    col.actions<Row>(actionsFor, {
        label: (row) =>
            trans('Actions for :subject', { subject: `@${row.username}` }),
    }),
]);
</script>

<template>
    <Head :title="$t('Blocked profiles')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Blocked profiles')"
            :description="
                $t(
                    'A blocked profile answers 404 to everyone until it is unblocked.',
                )
            "
        />
        <DataTable
            data-test="hidden-profiles-table"
            :columns="columns"
            :data="props.profiles.data"
            :sorting="[]"
            :pagination="pagination"
            :get-row-id="(row: Row) => `${row.brandId}:${row.id}`"
            :items-label="$t('profiles')"
            :empty="{ message: $t('No profile is blocked.') }"
            :allowed-sorts="[]"
            @update:page="setPage"
        />
    </div>
</template>

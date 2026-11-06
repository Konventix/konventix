<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import type { RowAction } from '@/lib/rowActions';
import {
    block,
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

const props = defineProps<{
    profiles: Paginated;
    brands: Konventix.Community.Data.BlockableBrandData[];
}>();

type BlockInput = Konventix.Community.Data.BlockProfileData;

const ask = useConfirm();
const form = useForm<BlockInput & { brand: string }>({
    brand: props.brands[0]?.id ?? '',
    username: '',
    reason: '',
});

async function submitBlock(event: Event): Promise<void> {
    const confirmed = await ask(
        {
            title: trans('Block @:name?', { name: form.username }),
            body: trans(
                'The profile answers 404 to everyone, its owner included, and the owner is told why. You can unblock it here.',
            ),
            confirmLabel: trans('Block'),
            destructive: true,
        },
        (event.target as HTMLElement | null)?.querySelector('button'),
    );

    if (!confirmed) {
        return;
    }

    form.transform(({ username, reason }) => ({ username, reason })).post(
        block(form.brand).url,
        {
            preserveScroll: true,
            onSuccess: () => form.reset('username', 'reason'),
        },
    );
}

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
        <Card v-if="props.brands.length > 0" class="border-border bg-surface">
            <CardHeader>
                <CardTitle>{{ $t('Block a profile') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <form
                    class="grid grid-cols-1 gap-4 md:grid-cols-3"
                    data-test="block-profile-form"
                    @submit.prevent="submitBlock"
                >
                    <div class="grid gap-2">
                        <Label for="block-brand">{{ $t('Brand') }}</Label>
                        <NativeSelect id="block-brand" v-model="form.brand">
                            <option
                                v-for="brand in props.brands"
                                :key="brand.id"
                                :value="brand.id"
                            >
                                {{ brand.name }}
                            </option>
                        </NativeSelect>
                    </div>
                    <div class="grid gap-2">
                        <Label for="block-username">{{ $t('Username') }}</Label>
                        <input
                            id="block-username"
                            v-model="form.username"
                            type="text"
                            maxlength="64"
                            required
                            class="h-9 rounded-md border border-border bg-surface px-3 text-sm text-text"
                        />
                        <InputError :message="form.errors.username" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="block-reason">
                            {{ $t('Reason the owner is shown') }}
                        </Label>
                        <input
                            id="block-reason"
                            v-model="form.reason"
                            type="text"
                            maxlength="255"
                            required
                            class="h-9 rounded-md border border-border bg-surface px-3 text-sm text-text"
                        />
                        <InputError :message="form.errors.reason" />
                    </div>
                    <div class="md:col-span-3">
                        <Button type="submit" :disabled="form.processing">
                            {{ $t('Block') }}
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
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

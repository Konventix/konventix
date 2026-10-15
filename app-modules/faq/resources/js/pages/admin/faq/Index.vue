<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import { toast } from 'vue-sonner';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { index, order } from '@/routes/admin/faq';
import {
    create as createCategory,
    destroy as destroyCategory,
    edit as editCategory,
    publish as publishCategory,
    unpublish as unpublishCategory,
} from '@/routes/admin/faq/categories';
import OrderButtons from '../../../components/admin/OrderButtons.vue';
import { firstError } from '../../../lib/firstError';
import { useOrderedList } from '../../../lib/useOrderedList';

/**
 * The help page's categories of one brand, in the order readers see them.
 * The order is edited locally with up/down and saved in one go.
 */
type Row = Konventix.Faq.Data.FaqCategoryRowData;

const props = defineProps<{
    brand: { id: string; name: string };
    brands: { id: string; name: string }[];
    categories: Row[];
}>();

const list = useOrderedList(() => props.categories);

useUnsavedChanges(() => list.dirty.value);

function switchBrand(event: Event): void {
    router.get(index().url, {
        brand: (event.target as HTMLSelectElement).value,
    });
}

function showError(errors: Record<string, string>): void {
    toast.error(firstError(errors) ?? trans('Something went wrong.'));
}

function saveOrder(): void {
    router.put(
        order().url,
        { brand_id: props.brand.id, ids: list.ids.value },
        { preserveScroll: true, onError: showError },
    );
}

const createUrl = computed(
    () => createCategory({ query: { brand: props.brand.id } }).url,
);

const columns: ColumnDef<Row>[] = [
    col.primary<Row>('title', {
        label: trans('Category'),
        href: (row) => editCategory(row.id),
    }),
    col.number<Row>('entryCount', { label: trans('Questions') }),
    col.custom<Row>('status', {
        label: trans('Status'),
        cell: (row) =>
            h(Badge, { variant: row.published ? 'default' : 'outline' }, () =>
                row.published ? trans('Published') : trans('Draft'),
            ),
    }),
    col.custom<Row>('order', {
        label: trans('Sort order'),
        cell: (row) =>
            h(OrderButtons, {
                name: row.title,
                first: list.indexOf(row.id) === 0,
                last: list.indexOf(row.id) === list.ids.value.length - 1,
                onUp: () => list.up(row.id),
                onDown: () => list.down(row.id),
            }),
    }),
    col.actions<Row>(
        (row) => [
            {
                label: trans('Edit'),
                ariaLabel: trans('Edit :name', { name: row.title }),
                href: editCategory(row.id),
                inline: true,
            },
            {
                label: row.published ? trans('Unpublish') : trans('Publish'),
                ariaLabel: `${row.published ? trans('Unpublish') : trans('Publish')}: ${row.title}`,
                onSelect: () => {
                    const url = row.published
                        ? unpublishCategory(row.id).url
                        : publishCategory(row.id).url;

                    if (row.published) {
                        router.delete(url, { preserveScroll: true });
                    } else {
                        router.post(url, {}, { preserveScroll: true });
                    }
                },
            },
            {
                label: trans('Delete'),
                ariaLabel: `${trans('Delete')}: ${row.title}`,
                destructive: true,
                confirm: {
                    title:
                        row.entryCount > 0
                            ? trans(
                                  'Delete this category with all its questions? This cannot be undone.',
                              )
                            : trans(
                                  'Delete this category? This cannot be undone.',
                              ),
                    confirmLabel: trans('Delete'),
                    cancelLabel: trans('Keep it'),
                },
                onSelect: () =>
                    router.delete(destroyCategory(row.id).url, {
                        data: { with_entries: row.entryCount > 0 },
                        preserveScroll: true,
                        onError: showError,
                    }),
            },
        ],
        { label: (row) => row.title },
    ),
];
</script>

<template>
    <Head :title="$t('Help/FAQ')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Help/FAQ')"
            :description="
                $t('The categories and questions of :brand’s help page.', {
                    brand: brand.name,
                })
            "
        >
            <Button as-child>
                <Link :href="createUrl">
                    <Plus class="size-4" />
                    {{ $t('New category') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <div v-if="brands.length > 1" class="grid max-w-xs gap-2">
            <Label for="faq-brand">{{ $t('Brand') }}</Label>
            <NativeSelect
                id="faq-brand"
                :value="brand.id"
                @change="switchBrand"
            >
                <option
                    v-for="option in brands"
                    :key="option.id"
                    :value="option.id"
                >
                    {{ option.name }}
                </option>
            </NativeSelect>
        </div>

        <DataTable
            data-test="faq-categories-table"
            :columns="columns"
            :data="list.rows.value"
            :get-row-id="(row: Row) => row.id"
            :items-label="$t('categories')"
            :empty="{
                message: $t('No categories yet — add the first one.'),
                action: { label: $t('New category'), href: createUrl },
            }"
        />

        <div class="flex items-center gap-3">
            <Button
                type="button"
                :disabled="!list.dirty.value"
                @click="saveOrder"
            >
                {{ $t('Save order') }}
            </Button>
            <span
                v-if="list.dirty.value"
                role="status"
                class="text-sm text-warning"
            >
                {{ $t('Unsaved changes') }}
            </span>
        </div>
    </div>
</template>

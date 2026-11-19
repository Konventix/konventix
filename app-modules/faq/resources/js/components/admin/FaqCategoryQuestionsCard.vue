<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { toast } from 'vue-sonner';
import { DataTable, col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    create as createEntry,
    edit as editEntry,
    order as orderEntries,
    publish as publishEntry,
    unpublish as unpublishEntry,
} from '@/routes/admin/faq/entries';
import { firstError } from '../../lib/firstError';
import type { useOrderedList } from '../../lib/useOrderedList';
import OrderButtons from './OrderButtons.vue';

type EntryRow = Konventix.Faq.Data.FaqEntryRowData;

/**
 * A category's questions in reading order with the publish switch. The page
 * owns the ordered list: its unsaved-order state feeds the page's guard.
 */
const props = defineProps<{
    category: Konventix.Faq.Data.FaqCategoryEditData;
    list: ReturnType<typeof useOrderedList<EntryRow>>;
}>();

const list = props.list;

function saveOrder(): void {
    router.put(
        orderEntries(props.category.id).url,
        { ids: list.ids.value },
        {
            preserveScroll: true,
            onError: (errors) =>
                toast.error(
                    firstError(errors) ?? trans('Something went wrong.'),
                ),
        },
    );
}

function setPublished(entry: EntryRow, published: boolean): void {
    if (published) {
        router.post(publishEntry(entry.id).url, {}, { preserveScroll: true });
    } else {
        router.delete(unpublishEntry(entry.id).url, { preserveScroll: true });
    }
}

const columns: ColumnDef<EntryRow>[] = [
    col.primary<EntryRow>('question', {
        label: trans('Question'),
        href: (row) => editEntry(row.id),
    }),
    col.custom<EntryRow>('visibility', {
        label: trans('Visible to'),
        cell: (row) =>
            h(
                Badge,
                {
                    variant:
                        row.visibility === 'members' ? 'secondary' : 'outline',
                },
                () =>
                    row.visibility === 'members'
                        ? trans('Members only')
                        : trans('Everyone'),
            ),
    }),
    col.custom<EntryRow>('published', {
        label: trans('Published'),
        cell: (row) =>
            h('input', {
                type: 'checkbox',
                class: 'size-4 rounded border-border',
                checked: row.published,
                'aria-label': `${trans('Published')}: ${row.question}`,
                onChange: (event: Event) =>
                    setPublished(
                        row,
                        (event.target as HTMLInputElement).checked,
                    ),
            }),
    }),
    col.custom<EntryRow>('order', {
        label: trans('Sort order'),
        cell: (row) =>
            h(OrderButtons, {
                name: row.question,
                first: list.indexOf(row.id) === 0,
                last: list.indexOf(row.id) === list.ids.value.length - 1,
                onUp: () => list.up(row.id),
                onDown: () => list.down(row.id),
            }),
    }),
    col.actions<EntryRow>(
        (row) => [
            {
                label: trans('Edit'),
                ariaLabel: trans('Edit :name', { name: row.question }),
                href: editEntry(row.id),
                inline: true,
            },
        ],
        { label: (row) => row.question },
    ),
];
</script>

<template>
    <Card>
        <CardHeader class="flex flex-row items-center justify-between">
            <CardTitle>{{ $t('Questions') }}</CardTitle>
            <Button as-child>
                <Link :href="createEntry(props.category.id).url">
                    <Plus class="size-4" />
                    {{ $t('New question') }}
                </Link>
            </Button>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4">
            <DataTable
                data-test="faq-entries-table"
                :columns="columns"
                :data="list.rows.value"
                :get-row-id="(row: EntryRow) => row.id"
                :items-label="$t('questions')"
                :empty="{
                    message: $t('No questions here yet.'),
                    action: {
                        label: $t('New question'),
                        href: createEntry(props.category.id).url,
                    },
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
        </CardContent>
    </Card>
</template>

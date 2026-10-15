<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Trash2 } from '@lucide/vue';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { toast } from 'vue-sonner';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useConfirm } from '@/composables/useConfirm';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { index } from '@/routes/admin/faq';
import {
    destroy as destroyCategory,
    store as storeCategory,
    update as updateCategory,
} from '@/routes/admin/faq/categories';
import {
    create as createEntry,
    edit as editEntry,
    order as orderEntries,
    publish as publishEntry,
    unpublish as unpublishEntry,
} from '@/routes/admin/faq/entries';
import OrderButtons from '../../../components/admin/OrderButtons.vue';
import { firstError } from '../../../lib/firstError';
import { useOrderedList } from '../../../lib/useOrderedList';

/**
 * One category, new or existing: its title, link part and description, and
 * (once it exists) its questions in reading order with the publish switch.
 */
type EntryRow = Konventix.Faq.Data.FaqEntryRowData;

const props = defineProps<{
    brand: { id: string; name: string };
    category: Konventix.Faq.Data.FaqCategoryEditData | null;
    entries: EntryRow[];
}>();

const form = useForm({
    brand_id: props.brand.id,
    title: props.category?.title ?? '',
    slug: props.category?.slug ?? '',
    description: props.category?.description ?? '',
    published: props.category?.published ?? false,
});

const list = useOrderedList(() => props.entries);
const page = usePage();

useUnsavedChanges(() => form.isDirty || list.dirty.value);

const titleField = useFormField('title', { scope: 'faq-category' });
const slugField = useFormField('slug', { scope: 'faq-category', hint: true });
const descriptionField = useFormField('description', { scope: 'faq-category' });

function submit(): void {
    const options = {
        preserveScroll: true,
        onError: () => void focusFirstInvalid(),
    };

    if (props.category === null) {
        form.post(storeCategory().url, options);

        return;
    }

    form.put(updateCategory(props.category.id).url, options);
}

function saveOrder(): void {
    if (props.category === null) {
        return;
    }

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

const ask = useConfirm();

async function destroy(): Promise<void> {
    if (
        props.category === null ||
        !(await ask({
            title:
                props.entries.length > 0
                    ? trans(
                          'Delete this category with all its questions? This cannot be undone.',
                      )
                    : trans('Delete this category? This cannot be undone.'),
            confirmLabel: trans('Delete'),
            cancelLabel: trans('Keep it'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroyCategory(props.category.id).url, {
        data: { with_entries: props.entries.length > 0 },
        preserveScroll: true,
    });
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
    <Head :title="props.category?.title ?? $t('New category')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.category?.title ?? $t('New category')"
            :description="props.brand.name"
        >
            <Button variant="outline" as-child>
                <Link :href="index({ query: { brand: props.brand.id } }).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All categories') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form
            class="flex max-w-3xl flex-col gap-6"
            novalidate
            @submit.prevent="submit"
        >
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Details') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4">
                    <div class="grid gap-2">
                        <Label :for="titleField.id">{{ $t('Title') }}</Label>
                        <Input
                            v-model="form.title"
                            v-bind="titleField.inputAttrs(form.errors.title)"
                            maxlength="120"
                        />
                        <InputError
                            :id="titleField.errorId"
                            :message="form.errors.title"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="slugField.id">{{ $t('Link part') }}</Label>
                        <Input
                            v-model="form.slug"
                            v-bind="slugField.inputAttrs(form.errors.slug)"
                            maxlength="140"
                        />
                        <p
                            :id="slugField.hintId"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'Lowercase letters, digits and hyphens; part of the link to this category.',
                                )
                            }}
                        </p>
                        <InputError
                            :id="slugField.errorId"
                            :message="form.errors.slug"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="descriptionField.id">
                            {{ $t('Description') }}
                        </Label>
                        <Textarea
                            v-model="form.description"
                            v-bind="
                                descriptionField.inputAttrs(
                                    form.errors.description,
                                )
                            "
                            rows="3"
                            maxlength="500"
                        />
                        <InputError
                            :id="descriptionField.errorId"
                            :message="form.errors.description"
                        />
                    </div>
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="form.published"
                            type="checkbox"
                            class="size-4 rounded border-border"
                        />
                        {{ $t('Published') }}
                    </label>
                </CardContent>
            </Card>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save') }}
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

        <template v-if="props.category !== null">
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
                <CardContent class="grid gap-4">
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

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Delete') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-3">
                    <p class="text-sm text-text-muted">
                        {{
                            $t(
                                'Deleting the category also deletes all its questions.',
                            )
                        }}
                    </p>
                    <div>
                        <Button
                            type="button"
                            variant="destructive"
                            @click="destroy"
                        >
                            <Trash2 class="size-4" />
                            {{ $t('Delete category') }}
                        </Button>
                    </div>
                    <InputError
                        :message="
                            (page.props.errors as Record<string, string>)
                                .category
                        "
                    />
                </CardContent>
            </Card>
        </template>
    </div>
</template>

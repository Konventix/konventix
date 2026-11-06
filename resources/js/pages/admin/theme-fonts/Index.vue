<script setup lang="ts">
/**
 * The operator's font list (D-THM-03, ADR-0074): WOFF2 files a theme can
 * name as its heading or body font. Konventix serves them itself — never an
 * external font service — and whether a font may be used is the operator's
 * licence to check. A font whose family a theme names cannot be deleted.
 */
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import ThemeFontFields from '@/components/admin/theme/ThemeFontFields.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { destroy, store, update } from '@/routes/admin/theme-fonts';

defineProps<{
    fonts: Konventix.Platform.Data.ThemeFontData[];
}>();

// local-type: form state of the font upload and edit dialogs
type FontFields = {
    displayName: string;
    family: string;
    weights: number[];
    styles: string[];
};

const upload = useForm<FontFields & { file: File | null }>({
    file: null,
    displayName: '',
    family: '',
    weights: [400],
    styles: ['normal'],
});
const fileInput = ref<HTMLInputElement | null>(null);

const editing = ref<Konventix.Platform.Data.ThemeFontData | null>(null);
const edit = useForm<FontFields>({
    displayName: '',
    family: '',
    weights: [],
    styles: [],
});

useUnsavedChanges(
    () => upload.isDirty || (editing.value !== null && edit.isDirty),
);

const page = usePage();
const deleteError = computed<string | undefined>(
    () => (page.props.errors as Record<string, string | undefined>).font,
);

function onFileChange(event: Event): void {
    upload.file = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function submitUpload(): void {
    upload.post(store().url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            upload.reset();

            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
    });
}

function startEdit(font: Konventix.Platform.Data.ThemeFontData): void {
    edit.defaults({
        displayName: font.displayName,
        family: font.family,
        weights: [...font.weights],
        styles: [...font.styles],
    });
    edit.reset();
    edit.clearErrors();
    editing.value = font;
}

function closeEdit(open: boolean): void {
    if (!open) {
        editing.value = null;
    }
}

function submitEdit(): void {
    if (editing.value === null) {
        return;
    }

    edit.put(update(editing.value.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = null;
        },
    });
}

function remove(font: Konventix.Platform.Data.ThemeFontData): void {
    router.delete(destroy(font.id).url, { preserveScroll: true });
}

function sizeOf(bytes: number): string {
    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

type FontRow = Konventix.Platform.Data.ThemeFontData;

// The name opens the edit dialog, so it is a button styled as the primary
// link rather than a route link; a font a theme names cannot be deleted, so
// its Delete is left out of the menu.
const columns = [
    col.custom<FontRow>('displayName', {
        label: trans('Name'),
        cell: (row) =>
            h('div', { class: 'flex flex-col' }, [
                h(
                    'button',
                    {
                        type: 'button',
                        class: 'w-fit text-left font-medium text-primary underline underline-offset-4',
                        onClick: () => startEdit(row),
                    },
                    row.displayName,
                ),
                h(
                    'span',
                    { class: 'text-xs text-text-muted' },
                    `${row.family} · ${row.weights.join(', ')} · ${row.styles.join(', ')} · ${sizeOf(row.sizeBytes)}`,
                ),
            ]),
    }),
    col.custom<FontRow>('inUse', {
        label: trans('Status'),
        cell: (row) =>
            row.inUse
                ? h(Badge, { variant: 'secondary' }, () =>
                      trans('Used by a theme'),
                  )
                : '',
    }),
    col.actions<FontRow>(
        (row) => [
            {
                label: trans('Edit'),
                ariaLabel: trans('Edit :name', { name: row.displayName }),
                onSelect: () => startEdit(row),
                inline: true,
            },
            ...(row.inUse
                ? []
                : [
                      {
                          label: trans('Delete'),
                          onSelect: () => remove(row),
                          destructive: true as const,
                          confirm: {
                              title: trans('Delete the font :name?', {
                                  name: row.displayName,
                              }),
                              confirmLabel: trans('Delete'),
                          },
                      },
                  ]),
        ],
        {
            label: (row) =>
                trans('More actions for :name', { name: row.displayName }),
        },
    ),
];
</script>

<template>
    <Head :title="$t('Fonts')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Fonts')"
            :description="
                $t(
                    'WOFF2 files a theme can name as its heading or body font. Konventix serves them itself; whether a font may be used here is a question of its licence.',
                )
            "
        />

        <form
            class="grid max-w-xl gap-4 rounded-lg border border-border p-4"
            novalidate
            @submit.prevent="submitUpload"
        >
            <h2 class="text-sm font-medium">{{ $t('Upload a font') }}</h2>
            <div class="grid gap-1.5">
                <Label for="theme-font-file">{{
                    $t('Font file (WOFF2)')
                }}</Label>
                <input
                    id="theme-font-file"
                    ref="fileInput"
                    type="file"
                    accept=".woff2,font/woff2"
                    class="text-sm"
                    @change="onFileChange"
                />
                <InputError :message="upload.errors.file" />
            </div>
            <ThemeFontFields
                v-model:display-name="upload.displayName"
                v-model:family="upload.family"
                v-model:weights="upload.weights"
                v-model:styles="upload.styles"
                id-prefix="theme-font-upload"
                :errors="upload.errors"
            />
            <div class="flex items-center gap-3">
                <Button
                    type="submit"
                    :disabled="upload.processing || !upload.file"
                >
                    {{ upload.processing ? $t('Uploading…') : $t('Upload') }}
                </Button>
                <span
                    v-if="upload.isDirty"
                    role="status"
                    class="text-sm text-warning"
                >
                    {{ $t('Unsaved changes') }}
                </span>
            </div>
        </form>

        <InputError :message="deleteError" />

        <DataTable
            :columns="columns"
            :data="fonts"
            :get-row-id="(row) => String(row.id)"
            :empty="{ message: $t('No fonts yet.') }"
        />

        <Dialog :open="editing !== null" @update:open="closeEdit">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('Edit font') }}</DialogTitle>
                </DialogHeader>
                <form
                    class="grid gap-4"
                    novalidate
                    @submit.prevent="submitEdit"
                >
                    <ThemeFontFields
                        v-model:display-name="edit.displayName"
                        v-model:family="edit.family"
                        v-model:weights="edit.weights"
                        v-model:styles="edit.styles"
                        id-prefix="theme-font-edit"
                        :errors="edit.errors"
                    />
                    <div class="flex items-center gap-3">
                        <Button type="submit" :disabled="edit.processing">
                            {{ edit.processing ? $t('Saving…') : $t('Save') }}
                        </Button>
                        <span
                            v-if="edit.isDirty"
                            role="status"
                            class="text-sm text-warning"
                        >
                            {{ $t('Unsaved changes') }}
                        </span>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>

<script setup lang="ts">
/**
 * The operator's theme catalogue (ADR-0074, D-THM-04): themes every brand
 * may offer its members. A brand picks the ones it offers, and its default,
 * in its theme settings; a theme a brand offers or wears by default cannot
 * be deleted (spec §4).
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { fileFromChange, firstImportError } from '@/lib/themeImport';
import {
    create,
    destroy,
    duplicate,
    edit,
    exportMethod as exportTheme,
    importMethod as importTheme,
} from '@/routes/admin/theme-catalogue';

defineProps<{
    themes: Konventix.Platform.Data.CatalogueThemeRowData[];
}>();

const page = usePage();
const deleteError = computed<string | undefined>(
    () => (page.props.errors as Record<string, string | undefined>).theme,
);

const importForm = useForm<{ file: File | null }>({ file: null });
const fileInput = ref<HTMLInputElement | null>(null);

function submitImport(): void {
    importForm.post(importTheme().url, {
        forceFormData: true,
        errorBag: 'catalogueImport',
        preserveScroll: true,
        onSuccess: () => {
            importForm.reset();

            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
    });
}

function duplicateTheme(
    theme: Konventix.Platform.Data.CatalogueThemeRowData,
): void {
    router.post(duplicate(theme.id).url, {}, { preserveScroll: true });
}

function deleteTheme(
    theme: Konventix.Platform.Data.CatalogueThemeRowData,
): void {
    router.delete(destroy(theme.id).url, { preserveScroll: true });
}

type ThemeRow = Konventix.Platform.Data.CatalogueThemeRowData;

// A theme a brand offers or wears by default cannot be deleted (spec §4), so
// its Delete is left out of the menu rather than shown disabled.
const columns = [
    col.primary<ThemeRow>('name', {
        label: trans('Name'),
        href: (row) => edit(row.id),
        sub: (row) =>
            trans('Offered: :offered · Default: :default', {
                offered: String(row.offeredBy),
                default: String(row.defaultFor),
            }),
    }),
    col.actions<ThemeRow>(
        (row) => [
            {
                label: trans('Duplicate'),
                onSelect: () => duplicateTheme(row),
            },
            {
                label: trans('Export'),
                onSelect: () => window.location.assign(exportTheme(row.id).url),
            },
            ...(row.offeredBy + row.defaultFor > 0
                ? []
                : [
                      {
                          label: trans('Delete'),
                          onSelect: () => deleteTheme(row),
                          destructive: true as const,
                          confirm: {
                              title: trans('Delete the theme :name?', {
                                  name: row.name,
                              }),
                              confirmLabel: trans('Delete'),
                          },
                      },
                  ]),
        ],
        { label: (row) => trans('More actions for :name', { name: row.name }) },
    ),
];
</script>

<template>
    <Head :title="$t('Themes')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Themes')"
            :description="
                $t(
                    'Themes every brand can offer its members. A brand picks the ones it offers, and its default, in its theme settings.',
                )
            "
        >
            <Button as-child>
                <Link :href="create().url">{{ $t('New theme') }}</Link>
            </Button>
        </AdminPageHeader>

        <section
            aria-labelledby="catalogue-import-heading"
            class="grid max-w-xl gap-3 rounded-lg border border-border p-4"
        >
            <h2 id="catalogue-import-heading" class="text-sm font-medium">
                {{ $t('Import a theme file') }}
            </h2>
            <div class="grid gap-2">
                <Label for="catalogue-import-file">{{
                    $t('Theme file (JSON)')
                }}</Label>
                <input
                    id="catalogue-import-file"
                    ref="fileInput"
                    type="file"
                    accept="application/json,.json"
                    class="text-sm"
                    @change="importForm.file = fileFromChange($event)"
                />
                <InputError :message="firstImportError(importForm.errors)" />
            </div>
            <Button
                type="button"
                variant="outline"
                class="justify-self-start"
                :disabled="importForm.processing || !importForm.file"
                @click="submitImport"
            >
                {{ importForm.processing ? $t('Importing…') : $t('Import') }}
            </Button>
        </section>

        <InputError :message="deleteError" />

        <DataTable
            :columns="columns"
            :data="themes"
            :get-row-id="(row) => row.id"
            :empty="{
                message: $t('No themes in the catalogue yet.'),
                action: { label: $t('New theme'), href: create() },
            }"
        />
    </div>
</template>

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
    if (!confirm(trans('Delete the theme :name?', { name: theme.name }))) {
        return;
    }

    router.delete(destroy(theme.id).url, { preserveScroll: true });
}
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

        <p v-if="themes.length === 0" class="text-sm text-text-muted">
            {{ $t('No themes in the catalogue yet.') }}
        </p>

        <ul v-else class="grid gap-2">
            <li
                v-for="theme in themes"
                :key="theme.id"
                class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border p-3"
            >
                <div class="min-w-0">
                    <Link
                        :href="edit(theme.id).url"
                        class="font-medium underline-offset-4 hover:underline"
                    >
                        {{ theme.name }}
                    </Link>
                    <div class="text-xs text-text-muted">
                        {{
                            $t('Offered: :offered · Default: :default', {
                                offered: String(theme.offeredBy),
                                default: String(theme.defaultFor),
                            })
                        }}
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="duplicateTheme(theme)"
                    >
                        {{ $t('Duplicate') }}
                    </Button>
                    <a
                        :href="exportTheme(theme.id).url"
                        download
                        class="inline-flex h-8 items-center rounded-md border border-border px-3 text-sm hover:bg-subtle"
                    >
                        {{ $t('Export') }}
                    </a>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="theme.offeredBy + theme.defaultFor > 0"
                        @click="deleteTheme(theme)"
                    >
                        {{ $t('Delete') }}
                    </Button>
                </div>
            </li>
        </ul>
    </div>
</template>

<script setup lang="ts">
/**
 * Brand theme editor (ADR-0008, ADR-0074, ADR-0029): the brand's own theme
 * in the one theme editor every theme shares (`ThemeEditorForm`), plus the
 * file export and import. The page owns the form, the unsaved-changes guard
 * (ADR-0038) and the submit.
 */
import { Head, Link, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import BrandThemeSettingsDialog from '@/components/admin/theme/BrandThemeSettingsDialog.vue';
import ThemeEditorForm from '@/components/admin/theme/ThemeEditorForm.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { fileFromChange, firstImportError } from '@/lib/themeImport';
import { cloneShape } from '@/lib/themeShape';
import {
    exportMethod as exportTheme,
    importMethod as importTheme,
    update as updateTheme,
} from '@/routes/admin/brands/theme';
import type { ThemeFormFields } from '@/types/theme';

const props = defineProps<{
    brand: Konventix.Platform.Data.BrandSummaryData;
    document: Konventix.Platform.Data.ThemeDocumentData;
    catalog: Konventix.Platform.Data.ThemeCatalogData;
    fonts: Konventix.Platform.Data.ThemeFontData[];
    settings: Konventix.Platform.Data.BrandThemeSettingsViewData;
}>();

function fieldsOf(
    document: Konventix.Platform.Data.ThemeDocumentData,
): ThemeFormFields {
    return {
        tokens: { ...document.tokens },
        darkTokens: { ...document.darkTokens },
        shape: cloneShape(document.shape),
        fonts: { ...document.fonts },
    };
}

const form = useForm<ThemeFormFields>(fieldsOf(props.document));

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.put(updateTheme(props.brand.id).url, {
        preserveScroll: true,
    });
}

// Export and import. The export is a plain anchor, not an Inertia link: it
// is a file. The import is its own form with its own error bag, so a
// refused file never shows up under the editor — and the other way round.
const importForm = useForm<{ file: File | null }>({ file: null });
const fileInput = ref<HTMLInputElement | null>(null);

const ask = useConfirm();

// An import replaces the whole theme. ADR-0038: a dirty draft is never
// overwritten silently.
async function submitImport(): Promise<void> {
    if (
        form.isDirty &&
        !(await ask({
            title: trans(
                'You have unsaved changes. Importing a theme replaces them. Continue?',
            ),
            confirmLabel: trans('Import'),
            destructive: true,
        }))
    ) {
        return;
    }

    importForm.post(importTheme(props.brand.id).url, {
        forceFormData: true,
        errorBag: 'themeImport',
        preserveScroll: true,
        onSuccess: () => {
            form.defaults(fieldsOf(props.document));
            form.reset();
            importForm.reset();

            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
    });
}
</script>

<template>
    <Head :title="$t(':brand — Theme', { brand: brand.name })" />

    <div class="flex flex-col gap-6">
        <div>
            <Link
                href="/admin/brands"
                class="text-sm text-text-muted hover:text-text"
            >
                ← {{ $t('Back to brands') }}
            </Link>
            <div class="mt-2">
                <AdminPageHeader
                    :title="$t(':brand — Theme', { brand: brand.name })"
                >
                    <BrandThemeSettingsDialog
                        :brand="brand"
                        :settings="settings"
                    />
                </AdminPageHeader>
            </div>
            <p class="mt-2 max-w-2xl text-sm text-text-muted">
                {{
                    $t(
                        "The theme of :brand: colours, shape and fonts. Visitors see it unless the brand's theme settings choose another default; a value you leave alone keeps the platform default.",
                        { brand: brand.name },
                    )
                }}
            </p>
        </div>

        <form @submit.prevent="submit">
            <ThemeEditorForm
                v-model:tokens="form.tokens"
                v-model:dark-tokens="form.darkTokens"
                v-model:shape="form.shape"
                v-model:fonts="form.fonts"
                :catalog="catalog"
                :font-library="fonts"
                :errors="form.errors"
            >
                <template #actions>
                    <div class="flex items-center gap-3">
                        <Button type="submit" :disabled="form.processing">
                            {{
                                form.processing
                                    ? $t('Saving…')
                                    : $t('Save changes')
                            }}
                        </Button>
                        <span
                            v-if="form.isDirty"
                            role="status"
                            class="text-sm text-warning"
                        >
                            {{ $t('Unsaved changes') }}
                        </span>
                    </div>

                    <section
                        aria-labelledby="theme-transfer-heading"
                        class="space-y-3 rounded-lg border border-border p-4"
                    >
                        <h2
                            id="theme-transfer-heading"
                            class="text-sm font-medium"
                        >
                            {{ $t('Export and import') }}
                        </h2>
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'The export is a :format file: every colour token at its effective value in both schemes and which of them this theme overrides, the shape and the fonts, and a reference block naming each token, the ranges and the contrast rules — enough to hand to a designer or a coding agent as the starting point for a new theme. An import replaces the whole theme, is checked like a save, and still accepts a v2 or v1 file.',
                                    { format: 'konventix.brand-theme/v3' },
                                )
                            }}
                        </p>
                        <a
                            :href="exportTheme(brand.id).url"
                            download
                            class="inline-flex h-8 items-center rounded-md border border-border px-3 text-sm hover:bg-subtle"
                        >
                            {{ $t('Export') }}
                        </a>
                        <div class="grid gap-2">
                            <Label for="theme-import-file">{{
                                $t('Theme file (JSON)')
                            }}</Label>
                            <input
                                id="theme-import-file"
                                ref="fileInput"
                                type="file"
                                accept="application/json,.json"
                                class="text-sm"
                                @change="
                                    importForm.file = fileFromChange($event)
                                "
                            />
                            <InputError
                                :message="firstImportError(importForm.errors)"
                            />
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="
                                importForm.processing || !importForm.file
                            "
                            @click="submitImport"
                        >
                            {{
                                importForm.processing
                                    ? $t('Importing…')
                                    : $t('Import')
                            }}
                        </Button>
                    </section>
                </template>
            </ThemeEditorForm>
        </form>
    </div>
</template>

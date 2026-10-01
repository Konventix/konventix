<script setup lang="ts">
/**
 * A catalogue theme in the one theme editor (ADR-0074, D-THM-04) — create
 * and edit. Every brand may offer it; no brand can change it.
 */
import { Head, Link, useForm } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import ThemeEditorForm from '@/components/admin/theme/ThemeEditorForm.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { cloneShape } from '@/lib/themeShape';
import {
    exportMethod as exportTheme,
    index,
    store,
    update,
} from '@/routes/admin/theme-catalogue';
import type { ThemeFormFields } from '@/types/theme';

const props = defineProps<{
    theme: Konventix.Platform.Data.ThemeSummaryData | null;
    document: Konventix.Platform.Data.ThemeDocumentData;
    catalog: Konventix.Platform.Data.ThemeCatalogData;
    fonts: Konventix.Platform.Data.ThemeFontData[];
    usage: Konventix.Platform.Data.ThemeUsageData | null;
}>();

const form = useForm<ThemeFormFields & { name: string }>({
    name: props.theme?.name ?? '',
    tokens: { ...props.document.tokens },
    darkTokens: { ...props.document.darkTokens },
    shape: cloneShape(props.document.shape),
    fonts: { ...props.document.fonts },
});

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    if (props.theme === null) {
        form.post(store().url);

        return;
    }

    form.put(update(props.theme.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="theme?.name ?? $t('New theme')" />

    <div class="flex flex-col gap-6">
        <div>
            <Link
                :href="index().url"
                class="text-sm text-text-muted hover:text-text"
            >
                ← {{ $t('Back to themes') }}
            </Link>
            <div class="mt-2">
                <AdminPageHeader
                    :title="theme?.name ?? $t('New theme')"
                    :description="
                        $t(
                            'A catalogue theme: every brand can offer it, none can change it.',
                        )
                    "
                />
            </div>
            <p v-if="usage" class="mt-2 text-sm text-text-muted">
                {{
                    $t('Offered: :offered · Default: :default', {
                        offered: String(usage.offeredBy),
                        default: String(usage.defaultFor),
                    })
                }}
            </p>
        </div>

        <form class="grid gap-6" novalidate @submit.prevent="submit">
            <div class="grid max-w-md gap-1.5">
                <Label for="catalogue-theme-name">{{ $t('Name') }}</Label>
                <Input
                    id="catalogue-theme-name"
                    v-model="form.name"
                    :aria-invalid="form.errors.name ? 'true' : undefined"
                />
                <InputError :message="form.errors.name" />
            </div>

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
                    <div class="flex flex-wrap items-center gap-3">
                        <Button type="submit" :disabled="form.processing">
                            {{
                                form.processing
                                    ? $t('Saving…')
                                    : theme === null
                                      ? $t('Create')
                                      : $t('Save changes')
                            }}
                        </Button>
                        <a
                            v-if="theme"
                            :href="exportTheme(theme.id).url"
                            download
                            class="inline-flex h-9 items-center rounded-md border border-border px-3 text-sm hover:bg-subtle"
                        >
                            {{ $t('Export') }}
                        </a>
                        <span
                            v-if="form.isDirty"
                            role="status"
                            class="text-sm text-warning"
                        >
                            {{ $t('Unsaved changes') }}
                        </span>
                    </div>
                </template>
            </ThemeEditorForm>
        </form>
    </div>
</template>

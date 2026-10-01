<script setup lang="ts">
/**
 * The member's theme for this site (D-THM-07): one of the themes the brand
 * offers, or the brand's default. Saved with the account, per brand, on
 * the server; the stylesheet switches without a reload. Rendered only when
 * the brand offers a choice. Each option is a swatch drawn from its preview
 * data — colours, corners, shadow, heading font — without loading the
 * theme's stylesheet.
 */
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { applyThemeSelection } from '@/lib/brandTheme';
import { storedChoiceId } from '@/lib/themeChoice';
import { DEFAULT_FONT_STACK, loadThemeFonts } from '@/lib/themeFonts';
import { update as updateThemeChoice } from '@/routes/platform/theme-choice';

type Preview = Konventix.Platform.Data.ThemePreviewData;

const page = usePage();
const selection = computed(() => page.props.themeSelection);
const options = computed(() => selection.value?.options ?? []);
const chosen = computed<string | null>(() => storedChoiceId(selection.value));
const defaultName = computed<string>(
    () =>
        options.value.find(
            (option) => option.id === selection.value?.defaultThemeId,
        )?.name ?? '',
);

const field = useFormField('themeId', {
    scope: 'appearance-theme',
    hint: true,
});
const error = ref<string | undefined>(undefined);
const saving = ref(false);

function choose(themeId: string | null): void {
    if (themeId === chosen.value || saving.value) {
        return;
    }

    saving.value = true;

    router.put(
        updateThemeChoice().url,
        { themeId },
        {
            preserveScroll: true,
            onSuccess: () => {
                error.value = undefined;

                applyThemeSelection(page.props.themeSelection);
            },
            onError: (errors) => {
                error.value = errors.themeId;
                void focusFirstInvalid();
            },
            onFinish: () => {
                saving.value = false;
            },
        },
    );
}

function swatchStyle(preview: Preview): Record<string, string> {
    return {
        backgroundColor: preview.surface,
        color: preview.text,
        borderColor: preview.border,
        borderRadius: `${preview.radius}px`,
    };
}

function headingStyle(preview: Preview): Record<string, string> {
    return preview.headingFamily === null
        ? {}
        : { fontFamily: `"${preview.headingFamily}", ${DEFAULT_FONT_STACK}` };
}

function shadowLabel(shadow: string): string {
    if (shadow === 'none') {
        return trans('No shadow');
    }

    return shadow === 'hard' ? trans('Hard shadow') : trans('Soft shadow');
}

onMounted(() => {
    loadThemeFonts(
        options.value
            .filter(
                (option) =>
                    option.preview.headingFamily !== null &&
                    option.preview.headingFontUrl !== null,
            )
            .map((option) => ({
                family: option.preview.headingFamily as string,
                url: option.preview.headingFontUrl as string,
                weights: [400],
                styles: ['normal'],
            })),
    );
});
</script>

<template>
    <section
        v-if="options.length > 1"
        aria-labelledby="theme-choice-heading"
        class="space-y-3"
    >
        <div>
            <h2 id="theme-choice-heading" class="text-sm font-medium">
                {{ $t('Theme') }}
            </h2>
            <p :id="field.hintId" class="text-xs text-text-muted">
                {{
                    $t(
                        'Pick how this site looks for you. Your choice is kept with your account, for this site only.',
                    )
                }}
            </p>
        </div>

        <div
            role="radiogroup"
            aria-labelledby="theme-choice-heading"
            class="grid gap-3 sm:grid-cols-2"
        >
            <label
                :class="[
                    'flex cursor-pointer items-start gap-3 rounded-lg border border-border p-3',
                    chosen === null ? 'ring-2 ring-ring' : '',
                ]"
            >
                <input
                    type="radio"
                    name="theme-choice"
                    class="mt-1"
                    :checked="chosen === null"
                    :disabled="saving"
                    v-bind="field.memberAttrs(error)"
                    @change="choose(null)"
                />
                <span class="min-w-0">
                    <span class="block text-sm font-medium">{{
                        $t("The site's default")
                    }}</span>
                    <span class="block text-xs text-text-muted">{{
                        defaultName
                    }}</span>
                </span>
            </label>

            <label
                v-for="option in options"
                :key="option.id"
                :class="[
                    'flex cursor-pointer items-start gap-3 rounded-lg border border-border p-3',
                    chosen === option.id ? 'ring-2 ring-ring' : '',
                ]"
            >
                <input
                    type="radio"
                    name="theme-choice"
                    class="mt-1"
                    :checked="chosen === option.id"
                    :disabled="saving"
                    v-bind="field.memberAttrs(error)"
                    @change="choose(option.id)"
                />
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-medium">{{
                        option.name
                    }}</span>
                    <span
                        class="mt-2 flex items-center gap-2 border p-2"
                        :style="swatchStyle(option.preview)"
                        aria-hidden="true"
                    >
                        <span
                            class="px-2 py-0.5 text-xs font-medium"
                            :style="{
                                backgroundColor: option.preview.accent,
                                color: option.preview.onAccent,
                                borderRadius: `${option.preview.radius}px`,
                            }"
                        >
                            {{ 'Aa' }}
                        </span>
                        <span
                            class="text-xs"
                            :style="headingStyle(option.preview)"
                        >
                            {{ $t('Heading sample') }}
                        </span>
                    </span>
                    <span class="mt-1 block text-xs text-text-muted">
                        {{ shadowLabel(option.preview.shadow) }}
                    </span>
                </span>
            </label>
        </div>

        <InputError :id="field.errorId" :message="error" />
    </section>
</template>

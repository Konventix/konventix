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
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import InputError from '@/components/InputError.vue';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { applyThemeSelection } from '@/lib/brandTheme';
import { storedChoiceId } from '@/lib/themeChoice';
import { DEFAULT_FONT_STACK, loadThemeFonts } from '@/lib/themeFonts';
import {
    failSave,
    finishSave,
    idleSaves,
    requestSave,
    shownChoice,
} from '@/lib/themeSaveQueue';
import type { SaveQueue, SaveValue } from '@/lib/themeSaveQueue';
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
const root = useTemplateRef<HTMLElement>('root');
const saving = ref(false);

const queue = ref<SaveQueue>(idleSaves);
// The radios and the ring follow what the member asked for, not the server
// prop, which only catches up when a save lands.
const shown = computed<string | null>(() =>
    shownChoice(queue.value, chosen.value),
);
let unmounted = false;

onBeforeUnmount(() => {
    // Leaving the page interrupts the running save; whatever was queued
    // behind it must not be sent from a component that is gone.
    unmounted = true;
    queue.value = failSave();
});

function fail(message: string): void {
    error.value = message;
    // Back to the last saved value, and nothing queued is sent after it.
    queue.value = failSave();
}

function send(value: SaveValue): void {
    router.put(
        updateThemeChoice().url,
        { themeId: value.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                error.value = undefined;

                applyThemeSelection(page.props.themeSelection);
                // A prefetched page fires `success` too, with the choice of
                // its time: drop the cache so none of them can undo this one.
                // (A prefetch still in flight now lands in the cache
                // afterwards with the old choice; the next save or a full
                // load heals that.)
                router.flushAll();
            },
            onError: (errors) => {
                fail(
                    errors.themeId ??
                        trans('The choice could not be saved. Try again.'),
                );
                void focusFirstInvalid(root.value);
            },
            onNetworkError: () => {
                fail(trans('The choice did not reach the server. Try again.'));
                void focusFirstInvalid(root.value);

                return false;
            },
            onHttpException: () => {
                fail(trans('The choice could not be saved. Try again.'));
                void focusFirstInvalid(root.value);

                return false;
            },
            onFinish: () => {
                const step = finishSave(queue.value);

                queue.value = step.state;
                saving.value = queue.value.inFlight !== null;

                if (step.send !== null && !unmounted) {
                    send(step.send);
                }
            },
        },
    );
}

function choose(themeId: string | null): void {
    if (queue.value.inFlight === null && themeId === chosen.value) {
        return;
    }

    error.value = undefined;

    const step = requestSave(queue.value, themeId);

    queue.value = step.state;
    saving.value = true;

    if (step.send !== null) {
        send(step.send);
    }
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

function shadowLabel(kind: string): string {
    if (kind === 'none') {
        return trans('No shadow');
    }

    return kind === 'hard' ? trans('Hard shadow') : trans('Soft shadow');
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
        ref="root"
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
            :aria-busy="saving"
            aria-labelledby="theme-choice-heading"
            class="grid gap-3 sm:grid-cols-2"
        >
            <label
                :class="[
                    'flex cursor-pointer items-start gap-3 rounded-surfaces-panel edge-surfaces border-border p-3',
                    shown === null ? 'ring-2 ring-ring' : '',
                ]"
            >
                <input
                    type="radio"
                    name="theme-choice"
                    class="mt-1"
                    :checked="shown === null"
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
                    'flex cursor-pointer items-start gap-3 rounded-surfaces-panel edge-surfaces border-border p-3',
                    shown === option.id ? 'ring-2 ring-ring' : '',
                ]"
            >
                <input
                    type="radio"
                    name="theme-choice"
                    class="mt-1"
                    :checked="shown === option.id"
                    v-bind="field.memberAttrs(error)"
                    @change="choose(option.id)"
                />
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-medium">{{
                        option.name
                    }}</span>
                    <!-- Previews another theme, so its frame stays 1px (plan "Resolved" 25). -->
                    <!-- eslint-disable konventix/no-raw-shape-utilities -->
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
                    <!-- eslint-enable konventix/no-raw-shape-utilities -->
                    <span class="mt-1 block text-xs text-text-muted">
                        {{ shadowLabel(option.preview.shadow) }}
                    </span>
                </span>
            </label>
        </div>

        <InputError :id="field.errorId" :message="error" />
    </section>
</template>

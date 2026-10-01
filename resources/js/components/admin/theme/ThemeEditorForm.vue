<script setup lang="ts">
/**
 * The one theme editor (ADR-0074, D-THM-04): colours and shape of a brand
 * theme or a catalogue theme, with a live preview of both colour schemes
 * and the contrast report. The page owns the `useForm` — and with it the
 * unsaved-changes guard (ADR-0038) and the submit — and binds its fields
 * here with `v-model`; the page's own buttons go into the `actions` slot.
 */
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import ThemeColoursPanel from '@/components/admin/theme/ThemeColoursPanel.vue';
import ThemeContrastReport from '@/components/admin/theme/ThemeContrastReport.vue';
import ThemePreview from '@/components/admin/theme/ThemePreview.vue';
import ThemeShapePanel from '@/components/admin/theme/ThemeShapePanel.vue';
import InputError from '@/components/InputError.vue';
import { shapeVariables } from '@/lib/themeShape';

const props = defineProps<{
    catalog: Konventix.Platform.Data.ThemeCatalogData;
    errors: Partial<Record<string, string>>;
}>();

const tokens = defineModel<Record<string, string>>('tokens', {
    required: true,
});
const darkTokens = defineModel<Record<string, string>>('darkTokens', {
    required: true,
});
const shape = defineModel<Konventix.Platform.Data.ThemeShapeData>('shape', {
    required: true,
});

type Tab = 'colours' | 'shape';

const tab = ref<Tab>('colours');
const scheme = ref<'light' | 'dark'>('light');

const tabs = computed<{ value: Tab; label: string }[]>(() => [
    { value: 'colours', label: trans('Colours') },
    { value: 'shape', label: trans('Shape') },
]);

function defaultsFor(mode: 'light' | 'dark'): Record<string, string> {
    const defaults: Record<string, string> = {};

    for (const group of props.catalog.groups) {
        for (const token of group.tokens) {
            defaults[token.name] = mode === 'dark' ? token.dark : token.light;
        }
    }

    return defaults;
}

const lightEffective = computed<Record<string, string>>(() => ({
    ...defaultsFor('light'),
    ...tokens.value,
}));

const darkEffective = computed<Record<string, string>>(() => ({
    ...defaultsFor('dark'),
    ...darkTokens.value,
}));

const contrastTokens = computed<Record<string, string>>(() =>
    scheme.value === 'dark' ? darkEffective.value : lightEffective.value,
);

const previewShape = computed<Record<string, string>>(() =>
    shapeVariables(shape.value, props.catalog.shapeDefaults),
);

// A save can be refused for either map; show it whichever tab is open.
const tokenError = computed<string | undefined>(
    () => props.errors.tokens ?? props.errors.darkTokens,
);

const shapeErrorCount = computed<number>(
    () =>
        Object.keys(props.errors).filter((key) => key.startsWith('shape.'))
            .length,
);
</script>

<template>
    <div class="grid gap-6 lg:grid-cols-[minmax(0,420px)_1fr]">
        <div class="space-y-6">
            <div
                role="tablist"
                :aria-label="$t('Theme sections')"
                class="inline-flex rounded-lg border border-border p-1"
            >
                <button
                    v-for="option in tabs"
                    :id="`theme-tab-${option.value}`"
                    :key="option.value"
                    type="button"
                    role="tab"
                    :aria-selected="tab === option.value"
                    :aria-controls="`theme-panel-${option.value}`"
                    :class="[
                        'rounded-md px-3 py-1 text-sm transition',
                        tab === option.value
                            ? 'bg-accent text-on-accent'
                            : 'text-text-muted hover:text-text',
                    ]"
                    @click="tab = option.value"
                >
                    {{ option.label }}
                    <span
                        v-if="option.value === 'shape' && shapeErrorCount > 0"
                        class="ml-1 text-danger"
                    >
                        ({{ shapeErrorCount }})
                    </span>
                </button>
            </div>

            <div
                v-show="tab === 'colours'"
                id="theme-panel-colours"
                role="tabpanel"
                aria-labelledby="theme-tab-colours"
                class="space-y-4"
            >
                <ThemeColoursPanel
                    v-model:scheme="scheme"
                    v-model:tokens="tokens"
                    v-model:dark-tokens="darkTokens"
                    :groups="catalog.groups"
                />
                <InputError :message="tokenError" />
            </div>

            <div
                v-show="tab === 'shape'"
                id="theme-panel-shape"
                role="tabpanel"
                aria-labelledby="theme-tab-shape"
            >
                <ThemeShapePanel
                    v-model="shape"
                    :catalog="catalog"
                    :errors="errors"
                />
            </div>

            <slot name="actions" />
        </div>

        <div class="space-y-6 lg:sticky lg:top-4 lg:self-start">
            <ThemePreview
                :light-tokens="lightEffective"
                :dark-tokens="darkEffective"
                :shape-variables="previewShape"
            />
            <ThemeContrastReport
                :pairs="catalog.contrastPairs"
                :effective-tokens="contrastTokens"
            />
        </div>
    </div>
</template>

<script setup lang="ts">
/**
 * The colour half of the theme editor (ADR-0008): a light/dark switch and
 * the token grid for the scheme being edited. Each scheme is its own
 * override map, judged against its own defaults — a dark accent is meant to
 * look wrong beside the light palette.
 */
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import ThemeTokenGrid from '@/components/admin/theme/ThemeTokenGrid.vue';

defineProps<{
    groups: Konventix.Platform.Data.ThemeTokenGroupData[];
}>();

const scheme = defineModel<'light' | 'dark'>('scheme', { required: true });
const tokens = defineModel<Record<string, string>>('tokens', {
    required: true,
});
const darkTokens = defineModel<Record<string, string>>('darkTokens', {
    required: true,
});

const overrides = computed<Record<string, string>>(() =>
    scheme.value === 'dark' ? darkTokens.value : tokens.value,
);

function updateOverrides(next: Record<string, string>): void {
    if (scheme.value === 'dark') {
        darkTokens.value = next;

        return;
    }

    tokens.value = next;
}

function schemeLabel(option: 'light' | 'dark'): string {
    return option === 'dark' ? trans('Dark') : trans('Light');
}
</script>

<template>
    <div class="space-y-4">
        <div
            role="tablist"
            :aria-label="$t('Colour scheme')"
            class="inline-flex rounded-lg border border-border p-1"
        >
            <button
                v-for="option in ['light', 'dark'] as const"
                :key="option"
                type="button"
                role="tab"
                :aria-selected="scheme === option"
                :class="[
                    'rounded-md px-3 py-1 text-sm transition',
                    scheme === option
                        ? 'bg-accent text-on-accent'
                        : 'text-text-muted hover:text-text',
                ]"
                @click="scheme = option"
            >
                {{ schemeLabel(option) }}
            </button>
        </div>

        <ThemeTokenGrid
            :groups="groups"
            :model-value="overrides"
            :scheme="scheme"
            @update:model-value="updateOverrides"
        />
    </div>
</template>

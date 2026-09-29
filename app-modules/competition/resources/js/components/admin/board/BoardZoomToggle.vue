<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import type { Zoom } from './boardAxis';

/**
 * The board's time-window toggle (board design §7.3): whole event, one day,
 * six hours. Split out of `Board.vue` alongside `BoardBoxSizeSelect` (Task
 * 31's review) — the page is already at its size budget.
 *
 * Translated per option with `trans()` rather than `$t(option)`:
 * `TranslationCatalogTest` wants a literal call for every catalog key, not a
 * dynamic `$t(option)` lookup.
 */
const zooms: Zoom[] = ['event', 'day', 'six-hours'];
const model = defineModel<Zoom>({ required: true });

function label(value: Zoom): string {
    switch (value) {
        case 'day':
            return trans('One day');
        case 'six-hours':
            return trans('Six hours');
        default:
            return trans('Whole event');
    }
}
</script>

<template>
    <div class="flex gap-1" role="group" :aria-label="$t('Zoom')">
        <button
            v-for="option in zooms"
            :key="option"
            type="button"
            class="rounded-md border border-border px-3 py-1"
            :class="
                model === option
                    ? 'bg-accent text-on-accent'
                    : 'bg-surface text-text'
            "
            :aria-pressed="model === option"
            @click="model = option"
        >
            {{ label(option) }}
        </button>
    </div>
</template>

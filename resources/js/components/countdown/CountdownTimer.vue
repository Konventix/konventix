<script setup lang="ts">
import { useNow } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';

/**
 * Ported from LanCore's `components/countdown/CountdownTimer.vue`, converted
 * to semantic tokens (`bg-card` → `bg-surface-raised`, `text-muted-foreground`
 * → `text-text-muted`, ...): four tabular-nums segment cards, ticking every
 * second via `@vueuse/core`'s `useNow`.
 *
 * Shared by every module's countdown block (it lives with the host's
 * components, not with Event's). It has an after-state (0.34.0): a caller
 * that fills the `finished` slot gets that instead of four zeros the moment
 * the target passes, announced to screen readers once as a status — a
 * caller without the slot keeps the zeros, as the event countdown always did.
 */
const props = defineProps<{
    /** ISO-8601 instant the countdown is targeting, resolved server-side. */
    targetIso: string;
}>();

const now = useNow({ interval: 1000 });

const target = computed(() => new Date(props.targetIso).getTime());

/** Whether the target has been reached: the moment the `finished` slot takes over. */
const isOver = computed(() => target.value <= now.value.getTime());

const remaining = computed(() => {
    const diffMs = Math.max(0, target.value - now.value.getTime());
    const totalSeconds = Math.floor(diffMs / 1000);

    return {
        days: Math.floor(totalSeconds / 86400),
        hours: Math.floor((totalSeconds % 86400) / 3600),
        minutes: Math.floor((totalSeconds % 3600) / 60),
        seconds: totalSeconds % 60,
    };
});

const segments = computed(() => [
    { key: 'days', label: trans('Days'), value: remaining.value.days },
    { key: 'hours', label: trans('Hours'), value: remaining.value.hours },
    { key: 'minutes', label: trans('Minutes'), value: remaining.value.minutes },
    { key: 'seconds', label: trans('Seconds'), value: remaining.value.seconds },
]);
</script>

<template>
    <div
        v-if="!isOver || !$slots.finished"
        class="grid grid-cols-2 gap-3 sm:grid-cols-4"
        role="timer"
    >
        <div
            v-for="segment in segments"
            :key="segment.key"
            class="rounded-surfaces-panel edge-surfaces border-border bg-surface-raised px-4 py-6 text-center shadow-surfaces"
        >
            <div
                class="text-4xl font-semibold text-text tabular-nums sm:text-5xl"
            >
                {{ segment.value.toString().padStart(2, '0') }}
            </div>
            <div class="mt-2 text-xs tracking-wider text-text-muted uppercase">
                {{ segment.label }}
            </div>
        </div>
    </div>
    <!-- Present before the target passes so the swap is announced. -->
    <div v-if="$slots.finished" role="status">
        <slot v-if="isOver" name="finished" />
    </div>
</template>

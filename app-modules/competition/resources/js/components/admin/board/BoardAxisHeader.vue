<script setup lang="ts">
import { computed } from 'vue';
import { formatDateTime } from '@/lib/datetime';
import type { AxisRange } from './boardAxis';
import { dayBoundaries, xFor } from './boardAxis';

const props = defineProps<{
    range: AxisRange;
    width: number;
    zone: string | null;
}>();

const days = computed(() => dayBoundaries(props.range, props.zone ?? 'UTC'));
const hours = computed(() => {
    const ticks: number[] = [];
    const first = Math.ceil(props.range.start / 3_600_000) * 3_600_000;

    for (let at = first; at < props.range.end; at += 3_600_000) {
        ticks.push(at);
    }

    return ticks;
});
</script>

<template>
    <div
        class="relative h-10 border-b border-border text-xs text-text-muted"
        :style="{ width: `${props.width}px` }"
    >
        <div
            v-for="day in days"
            :key="day.date"
            class="absolute top-0 h-full border-l border-border pl-1 font-medium text-text"
            :style="{ left: `${xFor(day.at, props.range, props.width)}px` }"
        >
            <!-- datetime-raw: day.at — a local midnight on the event's wall clock, printed through formatDateTime with the event's zone -->
            {{
                formatDateTime(new Date(day.at).toISOString(), {
                    dateStyle: undefined,
                    timeStyle: undefined,
                    timeZone: props.zone ?? undefined,
                    weekday: 'short',
                    day: '2-digit',
                    month: '2-digit',
                })
            }}
        </div>
        <div
            v-for="hour in hours"
            :key="hour"
            class="absolute bottom-0 h-2 border-l border-border"
            :style="{ left: `${xFor(hour, props.range, props.width)}px` }"
            aria-hidden="true"
        />
    </div>
</template>

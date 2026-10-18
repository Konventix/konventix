<script setup lang="ts">
import { computed } from 'vue';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { chartColour } from './series';
import type { ChartColorIndex } from './series';

/**
 * A small trend line for a stat tile (`StatCard`'s default slot) on the
 * console dashboards (#503). Fixed size, no axes: it shows the shape, the
 * tile shows the number. Scaled between the series' own minimum and maximum
 * so a flat-ish trend is still readable; a flat one is drawn mid-height.
 *
 * Accessibility: `role="img"` named "title: first → last", the values as a
 * table behind a disclosure (`labels[i]`, else the position). SSR-safe: no
 * measurement, the size is a prop.
 */
const props = withDefaults(
    defineProps<{
        values: number[];
        title: string;
        valueLabel: string;
        labelHeader: string;
        emptyText: string;
        tableLabel: string;
        labels?: string[];
        colorIndex?: ChartColorIndex;
        width?: number;
        height?: number;
    }>(),
    { labels: () => [], colorIndex: 1, width: 96, height: 28 },
);

const PAD = 3;

const low = computed(() => Math.min(...props.values));
const high = computed(() => Math.max(...props.values));

function x(index: number): number {
    const n = props.values.length;

    return n <= 1
        ? props.width / 2
        : PAD + (index / (n - 1)) * (props.width - 2 * PAD);
}
function y(value: number): number {
    if (high.value === low.value) {
        return props.height / 2;
    }

    return (
        PAD +
        (1 - (value - low.value) / (high.value - low.value)) *
            (props.height - 2 * PAD)
    );
}

const path = computed(() =>
    props.values
        .map(
            (value, i) =>
                `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)} ${y(value).toFixed(1)}`,
        )
        .join(' '),
);

const summary = computed(() => {
    const first = props.values[0];
    const last = props.values[props.values.length - 1];

    return first === undefined || last === undefined
        ? props.title
        : `${props.title}: ${first} → ${last}`;
});
</script>

<template>
    <div class="flex flex-col gap-1">
        <p v-if="!values.length" class="text-xs text-text-muted">
            {{ emptyText }}
        </p>

        <template v-else>
            <svg
                :width="width"
                :height="height"
                :viewBox="`0 0 ${width} ${height}`"
                role="img"
                :aria-label="summary"
                class="block"
            >
                <path
                    :d="path"
                    fill="none"
                    :stroke="chartColour(colorIndex)"
                    stroke-width="2"
                    stroke-linejoin="round"
                    stroke-linecap="round"
                />
                <circle
                    :cx="x(values.length - 1)"
                    :cy="y(values[values.length - 1])"
                    r="2.5"
                    :fill="chartColour(colorIndex)"
                />
            </svg>

            <details class="text-xs">
                <summary class="cursor-pointer text-text-muted">
                    {{ tableLabel }}
                </summary>
                <Table class="mt-1">
                    <TableHeader>
                        <TableRow>
                            <TableHead>{{ labelHeader }}</TableHead>
                            <TableHead align="right">{{
                                valueLabel
                            }}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow v-for="(value, i) in values" :key="i">
                            <TableCell>{{
                                labels[i] ?? String(i + 1)
                            }}</TableCell>
                            <TableCell align="right">{{ value }}</TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </details>
        </template>
    </div>
</template>

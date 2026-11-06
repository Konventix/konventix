<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { chartColour, chartDotClass, foldSeries, seriesLabels } from './series';
import type { ChartColorIndex, ChartSeries } from './series';

/**
 * Vertical bars drawn as inline SVG, grouped (series side by side per label)
 * or stacked (series on top of each other per label) — the per-brand
 * breakdown and "turnout per event" of the console dashboards (#503).
 *
 * Props API:
 * - `series`: `{ label, colorIndex, points }` (charts/series.ts); points
 *   line up by position, the x labels are the longest series'. More than
 *   five series fold into one `othersLabel` series.
 * - `mode`: `'grouped'` (default) or `'stacked'`.
 * - `title`, `valueLabel`, `labelHeader`, `emptyText`, `tableLabel`,
 *   `height`: as on LineChart.
 *
 * Accessibility: `role="img"` with a one-sentence summary (each series'
 * total), a legend with names for two or more series, every bar's value in
 * its SVG `<title>` (the hover tooltip), and the data as a table behind a
 * disclosure. A zero value draws no bar but stays in the table. Bars are
 * separated by a 2 px card-coloured stroke. SSR: as LineChart.
 */
const props = withDefaults(
    defineProps<{
        series: ChartSeries[];
        mode?: 'grouped' | 'stacked';
        title: string;
        valueLabel: string;
        labelHeader: string;
        emptyText: string;
        tableLabel: string;
        othersLabel?: string;
        height?: number;
    }>(),
    {
        mode: 'grouped',
        othersLabel: () => trans('Others'),
        height: 160,
    },
);

const PAD = { top: 12, right: 12, bottom: 24, left: 36 };

const host = ref<HTMLElement | null>(null);
const width = ref(480);
let observer: ResizeObserver | null = null;

onMounted(() => {
    if (host.value) {
        width.value = Math.max(240, host.value.clientWidth || width.value);
        observer = new ResizeObserver(([entry]) => {
            width.value = Math.max(240, entry.contentRect.width);
        });
        observer.observe(host.value);
    }
});
onBeforeUnmount(() => observer?.disconnect());

const lines = computed(() => foldSeries(props.series, props.othersLabel));
const multi = computed(() => lines.value.length > 1);
const labels = computed(() => seriesLabels(lines.value));
const count = computed(() => labels.value.length);

function pointValue(line: ChartSeries, index: number): number {
    return line.points[index]?.value ?? 0;
}

const max = computed(() => {
    const tops = labels.value.map((_, index) =>
        props.mode === 'stacked'
            ? lines.value.reduce(
                  (sum, line) => sum + pointValue(line, index),
                  0,
              )
            : Math.max(
                  0,
                  ...lines.value.map((line) => pointValue(line, index)),
              ),
    );
    const top = Math.max(0, ...tops);

    return top === 0 ? 1 : top;
});

const innerW = computed(() => width.value - PAD.left - PAD.right);
const innerH = computed(() => props.height - PAD.top - PAD.bottom);
const base = computed(() => PAD.top + innerH.value);

function y(value: number): number {
    return base.value - (value / max.value) * innerH.value;
}

// local-type: drawing geometry computed in the component from its own series; no backend data
type Bar = {
    key: string;
    x: number;
    y: number;
    width: number;
    height: number;
    colorIndex: ChartColorIndex;
    text: string;
};

function barText(label: string, line: ChartSeries, value: number): string {
    return multi.value
        ? `${label} – ${line.label}: ${value}`
        : `${label}: ${value}`;
}

const bars = computed<Bar[]>(() => {
    const n = count.value;

    if (!n) {
        return [];
    }

    const slot = innerW.value / n;
    const group = slot * 0.7;
    const out: Bar[] = [];

    labels.value.forEach((label, index) => {
        const left = PAD.left + index * slot + (slot - group) / 2;

        if (props.mode === 'stacked') {
            let top = base.value;

            lines.value.forEach((line, k) => {
                const value = pointValue(line, index);

                if (value <= 0) {
                    return;
                }

                const height = (value / max.value) * innerH.value;
                top -= height;
                out.push({
                    key: `${index}-${k}`,
                    x: left,
                    y: top,
                    width: group,
                    height,
                    colorIndex: line.colorIndex,
                    text: barText(label, line, value),
                });
            });

            return;
        }

        const barWidth = group / lines.value.length;

        lines.value.forEach((line, k) => {
            const value = pointValue(line, index);

            if (value <= 0) {
                return;
            }

            out.push({
                key: `${index}-${k}`,
                x: left + k * barWidth,
                y: y(value),
                width: barWidth,
                height: base.value - y(value),
                colorIndex: line.colorIndex,
                text: barText(label, line, value),
            });
        });
    });

    return out;
});

const ticks = computed(() => [
    ...new Set([0, Math.round(max.value / 2), max.value]),
]);

function totalOf(line: ChartSeries): number {
    return line.points.reduce((sum, point) => sum + point.value, 0);
}

const summary = computed(() => {
    const first = labels.value[0];
    const last = labels.value[count.value - 1];

    if (first === undefined || last === undefined) {
        return props.title;
    }

    if (!multi.value) {
        return `${props.title}: ${first} – ${last}, ${totalOf(lines.value[0])}`;
    }

    return (
        `${props.title}: ${first} – ${last}; ` +
        lines.value.map((line) => `${line.label} ${totalOf(line)}`).join(', ')
    );
});
</script>

<template>
    <div ref="host" class="w-full">
        <p v-if="!count" class="text-sm text-text-muted">
            {{ emptyText }}
        </p>

        <template v-else>
            <svg
                :width="width"
                :height="height"
                :viewBox="`0 0 ${width} ${height}`"
                role="img"
                :aria-label="summary"
                class="block max-w-full"
            >
                <g v-for="tick in ticks" :key="tick" class="text-text-muted">
                    <line
                        :x1="PAD.left"
                        :x2="width - PAD.right"
                        :y1="y(tick)"
                        :y2="y(tick)"
                        stroke="currentColor"
                        stroke-opacity="0.2"
                    />
                    <text
                        :x="PAD.left - 6"
                        :y="y(tick) + 4"
                        text-anchor="end"
                        font-size="11"
                        fill="currentColor"
                    >
                        {{ tick }}
                    </text>
                </g>

                <rect
                    v-for="bar in bars"
                    :key="bar.key"
                    :x="bar.x.toFixed(1)"
                    :y="bar.y.toFixed(1)"
                    :width="bar.width.toFixed(1)"
                    :height="bar.height.toFixed(1)"
                    :fill="chartColour(bar.colorIndex)"
                    class="stroke-card"
                    stroke-width="2"
                    data-test="bar"
                >
                    <title>{{ bar.text }}</title>
                </rect>

                <text
                    :x="PAD.left"
                    :y="height - 6"
                    text-anchor="start"
                    font-size="11"
                    class="fill-text-muted"
                >
                    {{ labels[0] }}
                </text>
                <text
                    v-if="count > 1"
                    :x="width - PAD.right"
                    :y="height - 6"
                    text-anchor="end"
                    font-size="11"
                    class="fill-text-muted"
                >
                    {{ labels[count - 1] }}
                </text>
            </svg>

            <ul
                v-if="multi"
                class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-text-muted"
            >
                <li
                    v-for="(line, index) in lines"
                    :key="`legend-${index}-${line.label}`"
                    class="flex items-center gap-1.5"
                    data-test="legend-item"
                >
                    <span
                        class="size-2 rounded-full"
                        :class="chartDotClass[line.colorIndex]"
                        aria-hidden="true"
                    />
                    <span>{{ line.label }}</span>
                </li>
            </ul>

            <details class="mt-2 text-sm">
                <summary class="cursor-pointer text-text-muted">
                    {{ tableLabel }}
                </summary>
                <Table class="mt-2">
                    <TableHeader>
                        <TableRow>
                            <TableHead>{{ labelHeader }}</TableHead>
                            <TableHead
                                v-for="(line, index) in lines"
                                :key="`head-${index}-${line.label}`"
                                align="right"
                                >{{
                                    multi ? line.label : valueLabel
                                }}</TableHead
                            >
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow v-for="(label, i) in labels" :key="i">
                            <TableCell>{{ label }}</TableCell>
                            <TableCell
                                v-for="(line, lineIndex) in lines"
                                :key="`cell-${lineIndex}-${line.label}`"
                                align="right"
                                >{{ pointValue(line, i) }}</TableCell
                            >
                        </TableRow>
                    </TableBody>
                </Table>
            </details>
        </template>
    </div>
</template>

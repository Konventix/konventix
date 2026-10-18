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
import type { ChartPoint, ChartSeries } from './series';

/**
 * A line chart drawn as inline SVG (no chart dependency). Built for the
 * organiser dashboard (#92) as a single series with a soft area; since the
 * console dashboards (#503) it also draws several series (revenue and
 * refunds, this event against the last one, one line per brand).
 *
 * Props API:
 * - `points`: ordered `{ label, value }` — the original single-series form;
 *   `label` is the already-formatted x text (the component never formats
 *   dates, so SSR and client agree).
 * - `series`: several `{ label, colorIndex, points }` (charts/series.ts).
 *   When given it wins over `points`; more than five fold into one
 *   `othersLabel` series (the theme has five chart colours).
 * - `title`: short name of the chart, used for the accessible name.
 * - `valueLabel`: what the value is ("Tickets confirmed"), used in the
 *   tooltip and the table's header of a single series.
 * - `labelHeader`: header of the table's first column ("Date").
 * - `emptyText`: shown instead of the plot when there is no point.
 * - `tableLabel`: text of the toggle that reveals the data table.
 * - `othersLabel`: name of the folded series (default "Others", translated).
 * - `height`: plot height in px (default 160).
 *
 * Accessibility: the SVG is `role="img"` with a one-sentence summary, every
 * series has a legend entry with its name (never colour alone), and the same
 * data is a real table behind a disclosure. Colours are the theme's
 * `--chart-n` tokens, which carry light and dark values.
 * SSR: nothing touches `window`/`document` during setup; the width starts at
 * a default and a ResizeObserver takes over on mount.
 */
const props = withDefaults(
    defineProps<{
        points?: ChartPoint[];
        series?: ChartSeries[];
        title: string;
        valueLabel: string;
        labelHeader: string;
        emptyText: string;
        tableLabel: string;
        othersLabel?: string;
        height?: number;
    }>(),
    {
        points: () => [],
        series: () => [],
        othersLabel: () => trans('Others'),
        height: 160,
    },
);

const PAD = { top: 12, right: 12, bottom: 24, left: 36 };

const host = ref<HTMLElement | null>(null);
const width = ref(480);
const hovered = ref<number | null>(null);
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

// The original single-series call is one series named by `valueLabel`.
const lines = computed<ChartSeries[]>(() =>
    props.series.length
        ? foldSeries(props.series, props.othersLabel)
        : [{ label: props.valueLabel, colorIndex: 1, points: props.points }],
);
const multi = computed(() => lines.value.length > 1);
const labels = computed(() => seriesLabels(lines.value));
const count = computed(() => labels.value.length);

const max = computed(() => {
    const top = Math.max(
        0,
        ...lines.value.flatMap((line) => line.points.map((p) => p.value)),
    );

    return top === 0 ? 1 : top;
});

const innerW = computed(() => width.value - PAD.left - PAD.right);
const innerH = computed(() => props.height - PAD.top - PAD.bottom);

function x(index: number): number {
    const n = count.value;

    return (
        PAD.left +
        (n <= 1 ? innerW.value / 2 : (index / (n - 1)) * innerW.value)
    );
}
function y(value: number): number {
    return PAD.top + innerH.value - (value / max.value) * innerH.value;
}

function pathOf(line: ChartSeries): string {
    return line.points
        .map(
            (p, i) =>
                `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)} ${y(p.value).toFixed(1)}`,
        )
        .join(' ');
}

function lastPoint(line: ChartSeries): ChartPoint | undefined {
    return line.points[line.points.length - 1];
}

// The soft area belongs to the single series only: overlapping fills would
// hide one line behind another.
const areaPath = computed(() => {
    const only = lines.value[0];

    if (multi.value || !only || only.points.length < 2) {
        return '';
    }

    const base = PAD.top + innerH.value;

    return `${pathOf(only)} L${x(only.points.length - 1).toFixed(1)} ${base} L${x(0).toFixed(1)} ${base} Z`;
});

// Whole-number ticks only: 0, half, max (deduplicated for small maxima).
const ticks = computed(() => [
    ...new Set([0, Math.round(max.value / 2), max.value]),
]);

const summary = computed(() => {
    const first = labels.value[0];
    const last = labels.value[count.value - 1];

    if (first === undefined || last === undefined) {
        return props.title;
    }

    if (!multi.value) {
        return `${props.title}: ${first} – ${last}, ${lastPoint(lines.value[0])?.value ?? 0}`;
    }

    return (
        `${props.title}: ${first} – ${last}; ` +
        lines.value
            .map((line) => `${line.label} ${lastPoint(line)?.value ?? 0}`)
            .join(', ')
    );
});

function onMove(event: PointerEvent): void {
    const n = count.value;

    if (!n) {
        return;
    }

    const rect = (event.currentTarget as SVGElement).getBoundingClientRect();
    const rel = event.clientX - rect.left - PAD.left;
    hovered.value = Math.min(
        n - 1,
        Math.max(0, Math.round((rel / (innerW.value || 1)) * (n - 1))),
    );
}

const hoverLabel = computed(() =>
    hovered.value === null ? null : (labels.value[hovered.value] ?? null),
);
const hoverRows = computed(() =>
    hovered.value === null
        ? []
        : lines.value.map((line) => ({
              label: line.label,
              colorIndex: line.colorIndex,
              value: line.points[hovered.value as number]?.value ?? 0,
          })),
);
const tooltipLeft = computed(() => {
    if (hovered.value === null) {
        return 0;
    }

    return Math.min(Math.max(x(hovered.value), 60), width.value - 60);
});
</script>

<template>
    <div ref="host" class="w-full">
        <p v-if="!count" class="text-sm text-text-muted">
            {{ emptyText }}
        </p>

        <template v-else>
            <div class="relative">
                <svg
                    :width="width"
                    :height="height"
                    :viewBox="`0 0 ${width} ${height}`"
                    role="img"
                    :aria-label="summary"
                    class="block max-w-full touch-pan-y"
                    @pointermove="onMove"
                    @pointerleave="hovered = null"
                >
                    <g
                        v-for="tick in ticks"
                        :key="tick"
                        class="text-text-muted"
                    >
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

                    <path
                        v-if="areaPath"
                        :d="areaPath"
                        :fill="chartColour(lines[0].colorIndex)"
                        fill-opacity="0.12"
                    />
                    <path
                        v-for="(line, index) in lines"
                        :key="`line-${index}-${line.label}`"
                        :d="pathOf(line)"
                        fill="none"
                        :stroke="chartColour(line.colorIndex)"
                        stroke-width="2"
                        stroke-linejoin="round"
                        stroke-linecap="round"
                    />

                    <text
                        :x="x(0)"
                        :y="height - 6"
                        :text-anchor="count > 1 ? 'start' : 'middle'"
                        font-size="11"
                        class="fill-text-muted"
                    >
                        {{ labels[0] }}
                    </text>
                    <text
                        v-if="count > 1"
                        :x="x(count - 1)"
                        :y="height - 6"
                        text-anchor="end"
                        font-size="11"
                        class="fill-text-muted"
                    >
                        {{ labels[count - 1] }}
                    </text>

                    <template
                        v-for="(line, index) in lines"
                        :key="`end-${index}-${line.label}`"
                    >
                        <circle
                            v-if="line.points.length"
                            :cx="x(line.points.length - 1)"
                            :cy="y(lastPoint(line)?.value ?? 0)"
                            r="4"
                            :fill="chartColour(line.colorIndex)"
                            class="stroke-card"
                            stroke-width="2"
                        />
                    </template>

                    <g v-if="hovered !== null">
                        <line
                            :x1="x(hovered)"
                            :x2="x(hovered)"
                            :y1="PAD.top"
                            :y2="PAD.top + innerH"
                            stroke="currentColor"
                            stroke-opacity="0.4"
                            class="text-text-muted"
                        />
                        <circle
                            v-for="(row, index) in hoverRows"
                            :key="`hover-${index}-${row.label}`"
                            :cx="x(hovered)"
                            :cy="y(row.value)"
                            r="4"
                            :fill="chartColour(row.colorIndex)"
                            class="stroke-card"
                            stroke-width="2"
                        />
                    </g>
                </svg>

                <div
                    v-if="hoverLabel !== null"
                    class="pointer-events-none absolute top-0 -translate-x-1/2 rounded-controls edge-surfaces bg-card px-2 py-1 text-xs text-text shadow-overlays"
                    :style="{ left: `${tooltipLeft}px` }"
                    data-testid="chart-tooltip"
                >
                    <span class="text-text-muted">{{ hoverLabel }}</span>
                    <template v-if="!multi">
                        <br />
                        {{ valueLabel }}:
                        <strong>{{ hoverRows[0]?.value ?? 0 }}</strong>
                    </template>
                    <template v-else>
                        <span
                            v-for="(row, index) in hoverRows"
                            :key="`tip-${index}-${row.label}`"
                            class="flex items-center gap-1.5"
                        >
                            <span
                                class="size-2 rounded-full"
                                :class="chartDotClass[row.colorIndex]"
                                aria-hidden="true"
                            />
                            {{ row.label }}: <strong>{{ row.value }}</strong>
                        </span>
                    </template>
                </div>
            </div>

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
                                >{{ line.points[i]?.value ?? 0 }}</TableCell
                            >
                        </TableRow>
                    </TableBody>
                </Table>
            </details>
        </template>
    </div>
</template>

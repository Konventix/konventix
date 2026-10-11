<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';

/**
 * A single-series line chart with a soft area, drawn as inline SVG (no chart
 * dependency). Built for the organiser dashboard (#92) and reused by its
 * other cards.
 *
 * Props API:
 * - `points`: ordered `{ label, value }`; `label` is the already-formatted
 *   x text (the component never formats dates, so SSR and client agree).
 * - `title`: short name of the series, used for the accessible name.
 * - `valueLabel`: what the value is ("Tickets confirmed"), used in the
 *   tooltip and the table's header.
 * - `labelHeader`: header of the table's first column ("Date").
 * - `emptyText`: shown instead of the plot when `points` is empty.
 * - `tableLabel`: text of the toggle that reveals the data table.
 * - `height`: plot height in px (default 160).
 *
 * Accessibility: the SVG is `role="img"` with a one-sentence summary
 * (`aria-label`), and the same data is available as a real table behind a
 * disclosure, so nothing is colour-only or pointer-only. Colour is the
 * theme's `--chart-1` token, which carries both light and dark values.
 * SSR: nothing touches `window`/`document` during setup; the width starts at
 * a default and a ResizeObserver takes over on mount.
 */
const props = withDefaults(
    defineProps<{
        points: { label: string; value: number }[];
        title: string;
        valueLabel: string;
        labelHeader: string;
        emptyText: string;
        tableLabel: string;
        height?: number;
    }>(),
    { height: 160 },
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

const max = computed(() => {
    const top = Math.max(0, ...props.points.map((p) => p.value));

    return top === 0 ? 1 : top;
});

const innerW = computed(() => width.value - PAD.left - PAD.right);
const innerH = computed(() => props.height - PAD.top - PAD.bottom);

function x(index: number): number {
    const n = props.points.length;

    return (
        PAD.left +
        (n <= 1 ? innerW.value / 2 : (index / (n - 1)) * innerW.value)
    );
}
function y(value: number): number {
    return PAD.top + innerH.value - (value / max.value) * innerH.value;
}

const linePath = computed(() =>
    props.points
        .map(
            (p, i) =>
                `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)} ${y(p.value).toFixed(1)}`,
        )
        .join(' '),
);
const areaPath = computed(() => {
    if (props.points.length < 2) {
        return '';
    }

    const base = PAD.top + innerH.value;

    return `${linePath.value} L${x(props.points.length - 1).toFixed(1)} ${base} L${x(0).toFixed(1)} ${base} Z`;
});

// Whole-number ticks only: 0, half, max (deduplicated for small maxima).
const ticks = computed(() => [
    ...new Set([0, Math.round(max.value / 2), max.value]),
]);

const summary = computed(() => {
    const first = props.points[0];
    const last = props.points[props.points.length - 1];

    return first && last
        ? `${props.title}: ${first.label} – ${last.label}, ${last.value}`
        : props.title;
});

function onMove(event: PointerEvent): void {
    const n = props.points.length;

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

const hoverPoint = computed(() =>
    hovered.value === null ? null : props.points[hovered.value],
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
        <p v-if="!points.length" class="text-sm text-text-muted">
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
                        fill="var(--chart-1)"
                        fill-opacity="0.12"
                    />
                    <path
                        :d="linePath"
                        fill="none"
                        stroke="var(--chart-1)"
                        stroke-width="2"
                        stroke-linejoin="round"
                        stroke-linecap="round"
                    />

                    <text
                        :x="x(0)"
                        :y="height - 6"
                        :text-anchor="points.length > 1 ? 'start' : 'middle'"
                        font-size="11"
                        class="fill-text-muted"
                    >
                        {{ points[0].label }}
                    </text>
                    <text
                        v-if="points.length > 1"
                        :x="x(points.length - 1)"
                        :y="height - 6"
                        text-anchor="end"
                        font-size="11"
                        class="fill-text-muted"
                    >
                        {{ points[points.length - 1].label }}
                    </text>

                    <circle
                        :cx="x(points.length - 1)"
                        :cy="y(points[points.length - 1].value)"
                        r="4"
                        fill="var(--chart-1)"
                        class="stroke-card"
                        stroke-width="2"
                    />

                    <g v-if="hoverPoint && hovered !== null">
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
                            :cx="x(hovered)"
                            :cy="y(hoverPoint.value)"
                            r="4"
                            fill="var(--chart-1)"
                            class="stroke-card"
                            stroke-width="2"
                        />
                    </g>
                </svg>

                <div
                    v-if="hoverPoint"
                    class="pointer-events-none absolute top-0 -translate-x-1/2 rounded-controls edge-surfaces bg-card px-2 py-1 text-xs text-text shadow-overlays"
                    :style="{ left: `${tooltipLeft}px` }"
                    data-testid="chart-tooltip"
                >
                    <span class="text-text-muted">{{ hoverPoint.label }}</span>
                    <br />
                    {{ valueLabel }}: <strong>{{ hoverPoint.value }}</strong>
                </div>
            </div>

            <details class="mt-2 text-sm">
                <summary class="cursor-pointer text-text-muted">
                    {{ tableLabel }}
                </summary>
                <Table class="mt-2">
                    <TableHeader>
                        <TableRow>
                            <TableHead>{{ labelHeader }}</TableHead>
                            <TableHead align="right">{{
                                valueLabel
                            }}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow v-for="(p, i) in points" :key="i">
                            <TableCell>{{ p.label }}</TableCell>
                            <TableCell align="right">{{ p.value }}</TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </details>
        </template>
    </div>
</template>

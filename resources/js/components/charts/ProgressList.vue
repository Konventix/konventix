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

/**
 * Labelled progress bars against a limit — ticket types against capacity,
 * a mail budget's hour and day against their limits (console dashboards,
 * #503). An item without a limit (`max: null`, "unlimited") prints its
 * number and draws no bar; a bar at or past its limit turns `danger`; a
 * limit of zero or less is full from the start.
 *
 * The fill is an SVG `rect` whose `width` is the share in a 0..100 viewBox,
 * so there is no inline style at all. Accessibility: the list is
 * `role="img"` with a one-sentence summary, every number is printed as text
 * beside its bar, and the data is a table behind a disclosure.
 */
// local-type: the item the component is handed to draw; callers map their own data into it
type ProgressItem = { label: string; value: number; max: number | null };

const props = withDefaults(
    defineProps<{
        items: ProgressItem[];
        title: string;
        labelHeader: string;
        valueHeader: string;
        maxHeader: string;
        emptyText: string;
        tableLabel: string;
        unlimitedText?: string;
    }>(),
    { unlimitedText: '–' },
);

function share(item: ProgressItem): number {
    if (item.max === null) {
        return 0;
    }

    // A limit of zero or less admits nothing: the bar is full, as `full()` says.
    if (item.max <= 0) {
        return 100;
    }

    return Math.round(
        Math.min(100, Math.max(0, (item.value / item.max) * 100)),
    );
}

function full(item: ProgressItem): boolean {
    // A limit of zero or less is full whatever the value (even a negative one).
    return item.max !== null && (item.max <= 0 || item.value >= item.max);
}

const summary = computed(
    () =>
        `${props.title}: ` +
        props.items
            .map((item) =>
                item.max === null
                    ? `${item.label} ${item.value}`
                    : `${item.label} ${item.value} / ${item.max}`,
            )
            .join(', '),
);
</script>

<template>
    <div class="flex flex-col gap-2">
        <p v-if="!items.length" class="text-sm text-text-muted">
            {{ emptyText }}
        </p>

        <template v-else>
            <div role="img" :aria-label="summary">
                <ul class="flex flex-col gap-2">
                    <li
                        v-for="(item, index) in items"
                        :key="`${index}-${item.label}`"
                        class="flex flex-col gap-1"
                        data-test="progress-item"
                    >
                        <div
                            class="flex items-baseline justify-between gap-2 text-sm"
                        >
                            <span class="text-text">{{ item.label }}</span>
                            <span class="text-text-muted tabular-nums"
                                >{{ item.value
                                }}<template v-if="item.max !== null">
                                    / {{ item.max }}</template
                                ></span
                            >
                        </div>
                        <svg
                            v-if="item.max !== null"
                            class="h-2 w-full"
                            viewBox="0 0 100 2"
                            preserveAspectRatio="none"
                            aria-hidden="true"
                        >
                            <rect
                                width="100"
                                height="2"
                                rx="1"
                                class="fill-surface-muted"
                            />
                            <rect
                                :width="share(item)"
                                height="2"
                                rx="1"
                                :class="
                                    full(item) ? 'fill-danger' : 'fill-chart-1'
                                "
                                data-test="progress-bar"
                            />
                        </svg>
                    </li>
                </ul>
            </div>

            <details class="text-sm">
                <summary class="cursor-pointer text-text-muted">
                    {{ tableLabel }}
                </summary>
                <Table class="mt-2">
                    <TableHeader>
                        <TableRow>
                            <TableHead>{{ labelHeader }}</TableHead>
                            <TableHead align="right">{{
                                valueHeader
                            }}</TableHead>
                            <TableHead align="right">{{ maxHeader }}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow
                            v-for="(item, index) in items"
                            :key="`${index}-${item.label}`"
                        >
                            <TableCell>{{ item.label }}</TableCell>
                            <TableCell align="right">{{
                                item.value
                            }}</TableCell>
                            <TableCell align="right">{{
                                item.max ?? unlimitedText
                            }}</TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </details>
        </template>
    </div>
</template>

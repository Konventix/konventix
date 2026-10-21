<script setup lang="ts">
import { useId } from 'vue';
import {
    barShare,
    figuresText,
    statusText,
    statusTone,
} from '../../lib/ticketStats';
import type { StatsTone } from '../../lib/ticketStats';

/**
 * The `ticket-stats` static-page block (D-REG-25, D-REG-26): how many tickets
 * of an event are sold, as one event-wide sum or one row per registration
 * type — a status word, the figures and a bar, or the status alone when the
 * operator reduced the block to it.
 *
 * Props are resolved server-side by
 * `Konventix\Registration\Blocks\TicketStatsBlock::resolve()`. The numbers
 * arrive null in a block reduced to its status: this component has none to
 * hide, and prints only what a row carries. `found: false` — the event is
 * gone, another brand's, or not listable — renders nothing rather than
 * failing the page.
 *
 * The figures are those of the page's render, seconds to a few minutes old;
 * there is no polling, so the container is a status region only so that a
 * client-side visit which lands on a fresh rendering is announced politely,
 * and nothing in it ticks. The bar is decoration (`aria-hidden`): every
 * number it draws is printed beside it, and colour is never the only carrier
 * of a state — the status word says it. The fill is an SVG `rect` whose width
 * is the share in a 0..100 viewBox, so there is no inline style at all, and
 * every colour is a design token.
 *
 * The props are `Konventix.Registration.Data.TicketStatsResolvedData`,
 * spelled out because the SFC compiler cannot expand a global namespace type
 * inside `defineProps<>` (same as `TicketsForEventBlock.vue`).
 */
const props = defineProps<{
    found: boolean;
    heading: string | null;
    display: 'numbers' | 'status';
    rows: Konventix.Registration.Data.TicketStatsRowData[];
}>();

const headingId = useId();

const DOT_CLASS: Record<StatsTone, string> = {
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-danger',
    neutral: 'bg-text-muted',
};

const BAR_CLASS: Record<StatsTone, string> = {
    success: 'fill-chart-1',
    warning: 'fill-warning',
    danger: 'fill-danger',
    neutral: 'fill-chart-1',
};
</script>

<template>
    <section
        v-if="props.found && props.rows.length > 0"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
        data-test="ticket-stats"
    >
        <h2 :id="headingId" class="text-lg font-medium">
            {{ props.heading ?? $t('Ticket sales') }}
        </h2>

        <div role="status">
            <ul class="flex flex-col gap-3">
                <li
                    v-for="(row, index) in props.rows"
                    :key="`${index}-${row.name ?? ''}`"
                    class="flex flex-col gap-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
                    data-test="ticket-stats-row"
                >
                    <p
                        v-if="row.name"
                        class="font-medium break-words text-text"
                        data-test="ticket-stats-name"
                    >
                        {{ row.name }}
                    </p>

                    <p
                        class="flex items-start gap-2 text-sm font-medium text-text"
                        :data-state="row.state"
                        data-test="ticket-stats-status"
                    >
                        <span
                            class="mt-1.5 size-2.5 shrink-0 rounded-full"
                            :class="DOT_CLASS[statusTone(row.state)]"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 break-words">{{
                            statusText(row, props.display)
                        }}</span>
                    </p>

                    <template v-if="props.display === 'numbers'">
                        <svg
                            v-if="barShare(row) !== null"
                            class="h-2 w-full"
                            viewBox="0 0 100 2"
                            preserveAspectRatio="none"
                            aria-hidden="true"
                            data-test="ticket-stats-bar"
                        >
                            <rect
                                width="100"
                                height="2"
                                rx="1"
                                class="fill-surface-muted"
                            />
                            <rect
                                :width="barShare(row) ?? 0"
                                height="2"
                                rx="1"
                                :class="BAR_CLASS[statusTone(row.state)]"
                                :data-share="barShare(row)"
                                data-test="ticket-stats-fill"
                            />
                        </svg>
                        <p
                            v-if="figuresText(row)"
                            class="text-sm text-text-muted tabular-nums"
                            data-test="ticket-stats-figures"
                        >
                            {{ figuresText(row) }}
                        </p>
                    </template>
                </li>
            </ul>
        </div>
    </section>
</template>

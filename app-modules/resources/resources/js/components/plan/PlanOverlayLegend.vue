<script setup lang="ts">
import type { SeatOverlay } from './seatOverlays';
import {
    SEAT_COMPETITION_STATUSES,
    competitionStatusText,
    seatOverlayLabel,
    statusMarker,
} from './seatOverlays';

/**
 * What the words on the seats are (F3d, D-RES-05), beside the plan's legend
 * and on the printed sheet: which overlay is on, what an occupied seat
 * without a label means, and for the competition status what each marker
 * means — a filled dot while an entry is in play or still to come, a ring
 * once it is over, each with its word. Nothing while the overlay is off.
 * `large` is the beamer's.
 */
defineProps<{ overlay: SeatOverlay; large?: boolean }>();
</script>

<template>
    <div
        v-if="overlay !== 'none'"
        class="flex flex-wrap items-center gap-x-6 gap-y-1 text-text-muted [print-color-adjust:exact]"
        :class="large ? 'text-lg' : 'text-xs'"
        role="group"
        :aria-label="$t('Seat labels')"
        data-test="overlay-legend"
    >
        <span class="font-medium text-text">
            {{ $t('Seats show: :what', { what: seatOverlayLabel(overlay) }) }}
        </span>
        <ul
            v-if="overlay === 'status'"
            class="flex flex-wrap"
            :class="large ? 'gap-5' : 'gap-3'"
        >
            <li
                v-for="status in SEAT_COMPETITION_STATUSES"
                :key="status"
                class="inline-flex items-center gap-1"
                :data-status="status"
            >
                <svg
                    class="shrink-0"
                    :class="large ? 'size-5' : 'size-3'"
                    viewBox="0 0 10 10"
                    aria-hidden="true"
                >
                    <circle
                        cx="5"
                        cy="5"
                        r="3.5"
                        :fill="
                            statusMarker(status).filled
                                ? statusMarker(status).color
                                : 'var(--surface)'
                        "
                        :stroke="statusMarker(status).color"
                        stroke-width="1.5"
                    />
                </svg>
                {{ competitionStatusText(status) }}
            </li>
        </ul>
        <span v-if="overlay === 'team' || overlay === 'status'">
            {{
                $t(
                    'An occupied seat without a label: not in a tournament of this event.',
                )
            }}
        </span>
    </div>
</template>

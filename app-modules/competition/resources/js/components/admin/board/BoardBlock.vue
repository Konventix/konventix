<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { formatDateTime } from '@/lib/datetime';
import type { AxisRange } from './boardAxis';
import { xFor } from './boardAxis';
import { blockingClass, statusLabel } from './boardLabels';

/**
 * One block (board design §7.2, §7.5): the planned window as an outline,
 * the projected window as a fill whose height is the work done and whose
 * colour is the blocking ramp, the two dispersion markers joined by a line,
 * a badge when stalled or the row is critical, the whiskers on hover. A
 * focusable element with a name and a description, opened with Enter or
 * Space (ADR-0055 point 1).
 */
type Block = Konventix.Competition.Data.BoardBlockData;
type Row = Konventix.Competition.Data.BoardRowData;

const props = defineProps<{
    block: Block;
    row: Row;
    range: AxisRange;
    width: number;
    canDrag: boolean;
    zone: string | null;
}>();

const emit = defineEmits<{
    open: [];
    move: [deltaPx: number];
    resize: [deltaPx: number];
}>();

const x = (iso: string): number =>
    xFor(Date.parse(iso), props.range, props.width);

const planned = computed(() => ({
    left: x(props.block.plannedStartsAt),
    width: Math.max(
        2,
        x(props.block.plannedEndsAt) - x(props.block.plannedStartsAt),
    ),
}));
const projected = computed(() => ({
    left: x(props.block.projectedStartsAt),
    width: Math.max(
        2,
        x(props.block.projectedEndsAt) - x(props.block.projectedStartsAt),
    ),
}));

function markerX(key: string | null): number | null {
    const round = props.block.rounds.find((each) => each.key === key);

    return round === undefined
        ? null
        : x(round.projectedStartsAt) -
              projected.value.left +
              (x(round.projectedEndsAt) - x(round.projectedStartsAt)) / 2;
}

const left = computed(() => markerX(props.block.dispersionLeft));
const right = computed(() => markerX(props.block.dispersionRight));
const hovering = ref(false);
const whisker = computed(() => {
    const current =
        props.block.rounds.find((round) => round.current) ??
        props.block.rounds[0];

    return current === undefined
        ? null
        : {
              low: current.playMinutes,
              box: current.turnaround,
              high: current.turnaround + current.reserve,
          };
});

const description = computed(() =>
    [
        statusLabel(props.block.status),
        props.row.slackMinutes === null
            ? null
            : `${props.row.slackMinutes} ${trans('min')}`,
        `${Math.round(props.block.workDone * 100)} %`,
    ]
        .filter((part) => part !== null)
        .join(' · '),
);

let dragStart: number | null = null;
let dragKind: 'move' | 'resize' = 'move';

/**
 * Whether the `click` that follows a `pointerup` on this element should be
 * ignored: pointer capture keeps `click` targeted here even once the pointer
 * has moved away, so every `pointerdown`/`pointerup` pair that already
 * decided what it meant (open, move or resize) must not let that trailing
 * click decide again (Task 22 review — `up()` emitted `open` on a small
 * delta and the native click then re-fired `@click.self`).
 */
let suppressClick = false;

function down(event: PointerEvent, kind: 'move' | 'resize'): void {
    if (!props.canDrag) {
        return;
    }

    dragStart = event.clientX;
    dragKind = kind;
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
    event.stopPropagation();
}

function up(event: PointerEvent): void {
    if (dragStart === null) {
        return;
    }

    const delta = event.clientX - dragStart;
    dragStart = null;
    suppressClick = true;

    if (Math.abs(delta) < 3) {
        emit('open');

        return;
    }

    if (dragKind === 'move') {
        emit('move', delta);
    } else {
        emit('resize', delta);
    }
}

function openFromClick(): void {
    if (suppressClick) {
        suppressClick = false;

        return;
    }

    emit('open');
}
</script>

<template>
    <div
        class="absolute inset-y-1"
        :style="{ left: `${Math.min(planned.left, projected.left)}px` }"
    >
        <div
            class="absolute inset-y-0 rounded-md border border-dashed border-border"
            :style="{
                left: `${planned.left - Math.min(planned.left, projected.left)}px`,
                width: `${planned.width}px`,
            }"
            aria-hidden="true"
        />
        <div
            role="button"
            tabindex="0"
            class="absolute inset-y-0 overflow-hidden rounded-md border border-border bg-surface-raised focus-visible:ring-2 focus-visible:ring-ring"
            :class="props.canDrag ? 'cursor-grab' : 'cursor-pointer'"
            :style="{
                left: `${projected.left - Math.min(planned.left, projected.left)}px`,
                width: `${projected.width}px`,
            }"
            :aria-label="`${props.row.name}, ${props.block.name}`"
            :aria-description="description"
            @pointerdown="down($event, 'move')"
            @pointerup="up"
            @click.self="openFromClick"
            @keydown.enter.prevent="emit('open')"
            @keydown.space.prevent="emit('open')"
            @mouseenter="hovering = true"
            @mouseleave="hovering = false"
            @focus="hovering = true"
            @blur="hovering = false"
        >
            <div
                class="absolute inset-x-0 bottom-0"
                :class="blockingClass(props.block.blockingShare)"
                :style="{
                    height: `${Math.round(props.block.workDone * 100)}%`,
                }"
                aria-hidden="true"
            />
            <svg
                v-if="left !== null && right !== null"
                class="absolute inset-0 h-full w-full"
                aria-hidden="true"
            >
                <line
                    :x1="left"
                    :x2="right"
                    y1="50%"
                    y2="50%"
                    class="stroke-text"
                    stroke-width="2"
                />
                <line
                    :x1="left"
                    :x2="left"
                    y1="25%"
                    y2="75%"
                    class="stroke-text"
                    stroke-width="2"
                />
                <line
                    :x1="right"
                    :x2="right"
                    y1="25%"
                    y2="75%"
                    class="stroke-text"
                    stroke-width="2"
                />
            </svg>
            <span class="relative z-10 block truncate px-2 text-xs text-text">{{
                props.block.name
            }}</span>
            <span
                v-if="
                    props.block.status === 'stalled' ||
                    props.row.slackState === 'critical'
                "
                class="absolute top-1 right-1 z-10 rounded bg-danger px-1 text-[10px] text-danger-contrast"
            >
                {{
                    props.block.status === 'stalled'
                        ? $t('Stalled')
                        : $t('Critical')
                }}
            </span>
            <span
                v-if="props.canDrag"
                class="absolute inset-y-0 right-0 z-20 w-2 cursor-ew-resize"
                aria-hidden="true"
                @pointerdown="down($event, 'resize')"
                @pointerup="up"
            />
        </div>
        <div
            v-if="hovering"
            role="tooltip"
            class="absolute top-full z-30 mt-1 w-64 rounded-md border border-border bg-surface p-2 text-xs text-text shadow"
        >
            <p class="font-medium">
                {{ props.block.name }} · {{ statusLabel(props.block.status) }}
            </p>
            <p>
                {{ $t('Planned') }}:
                {{
                    formatDateTime(props.block.plannedStartsAt, {
                        timeZone: props.zone ?? undefined,
                    })
                }}
                –
                {{
                    formatDateTime(props.block.plannedEndsAt, {
                        timeZone: props.zone ?? undefined,
                    })
                }}
            </p>
            <p>
                {{ $t('Projected') }}:
                {{
                    formatDateTime(props.block.projectedStartsAt, {
                        timeZone: props.zone ?? undefined,
                    })
                }}
                –
                {{
                    formatDateTime(props.block.projectedEndsAt, {
                        timeZone: props.zone ?? undefined,
                    })
                }}
            </p>
            <p>
                {{ $t('Work done') }}:
                {{ Math.round(props.block.workDone * 100) }} % ·
                {{ $t('Dispersion') }}:
                {{ Math.round(props.block.dispersion * 100) }} %
            </p>
            <p>
                {{ $t('Blocking share') }}:
                {{ Math.round(props.block.blockingShare * 100) }} % ·
                {{ $t('Calibration') }}:
                {{ props.block.calibration.toFixed(2) }}
            </p>
            <p v-if="props.block.isLeaderboard">
                {{ $t('Verified entries') }}:
                {{ props.block.leaderboardVerified }} /
                {{ props.block.leaderboardExpected }}
            </p>
            <p v-else>
                {{ $t('Rounds') }}: {{ props.block.rounds.length
                }}<template v-if="whisker">
                    · {{ whisker.low }}–{{ whisker.box }}–{{ whisker.high }}
                    {{ $t('min') }}</template
                >
            </p>
        </div>
    </div>
</template>

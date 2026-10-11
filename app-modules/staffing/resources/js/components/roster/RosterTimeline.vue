<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { formatTime, toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import { update as shiftsUpdate } from '@/routes/admin/events/staffing/shifts';
import { dayLabel, formatRange } from '../../lib/roster';
import { actingShift } from '../../lib/rosterActions';
import {
    clampMove,
    clampResize,
    existingMinutes,
    hourBounds,
    layoutDay,
    minutesOnDay,
    snapMinutes,
    toWallClock,
} from '../../lib/timeline';
import type { Block } from '../../lib/timeline';
import TimelineBlock from './TimelineBlock.vue';

type Shift = Konventix.Staffing.Data.RosterShiftData;
type Mode = 'move' | 'start' | 'end';
type Span = { teamId: string; startMin: number; endMin: number };

/**
 * The roster's timeline view (design §4.1): one programme day at a time,
 * an hour grid, one lane per team with its shifts packed into sub-lanes.
 * A click opens the editor; a lead drags a block to move it (across lanes
 * changes its team) or its edges to change its times, snapped to 15
 * minutes. The drop sends the whole `ShiftInput` with the version it was
 * made against; a stale one is refused and the roster reloads.
 *
 * Touch: a drag starts only after a 300 ms press that has not wandered
 * more than 6px, so a swipe over the grid still scrolls the page.
 */
const props = defineProps<{
    roster: Konventix.Staffing.Data.RosterData;
}>();

const emit = defineEmits<{ edit: [Shift] }>();

const tz = computed(() => props.roster.event.timezone);

const LONG_PRESS_MS = 300;
const TOUCH_SLOP_PX = 6;
const CLICK_SLOP_PX = 4;

/** The days to switch between: the event's calendar, or the shifts' own dates without one. */
const days = computed(() => {
    if (props.roster.event.days.length > 0) {
        return props.roster.event.days.map((day) => ({
            date: day.date,
            label: dayLabel(day),
        }));
    }

    const dates = [
        ...new Set(
            props.roster.shifts.map((shift) =>
                toLocalDateTimeInput(shift.startsAt, tz.value).slice(0, 10),
            ),
        ),
    ].sort();

    return dates.map((date) => ({
        date,
        label: dayLabel({ dayId: date, date, label: null }),
    }));
});

/** Today when it is a day of the event, else the first day that has shifts. */
function initialDay(): string {
    const today = toLocalDateTimeInput(
        new Date().toISOString(),
        tz.value,
    ).slice(0, 10);
    const dates = days.value.map((day) => day.date);

    if (dates.includes(today)) {
        return today;
    }

    return (
        dates.find((date) =>
            props.roster.shifts.some(
                (shift) =>
                    minutesOnDay(shift.endsAt, date, tz.value) > 0 &&
                    minutesOnDay(shift.startsAt, date, tz.value) < 24 * 60,
            ),
        ) ??
        dates[0] ??
        today
    );
}

const date = ref(initialDay());

watch(days, (next) => {
    if (!next.some((day) => day.date === date.value)) {
        date.value = initialDay();
    }
});

/**
 * Moves sent and not yet answered, drawn where they were dropped until the
 * roster comes back — or put back where they were on a refusal.
 */
const optimistic = ref<
    Record<string, Pick<Shift, 'teamId' | 'startsAt' | 'endsAt'>>
>({});

const shifts = computed<Shift[]>(() =>
    props.roster.shifts.map((shift) => {
        const moved = optimistic.value[shift.id];

        return moved ? { ...shift, ...moved } : shift;
    }),
);

const shiftById = computed(
    () => new Map(shifts.value.map((shift) => [shift.id, shift])),
);

const bounds = computed(() => hourBounds(shifts.value, tz.value, date.value));
const rangeStart = computed(() => bounds.value.startHour * 60);
const rangeEnd = computed(() => bounds.value.endHour * 60);
const hours = computed(() =>
    Array.from(
        { length: bounds.value.endHour - bounds.value.startHour },
        (_, index) => bounds.value.startHour + index,
    ),
);

const lanes = computed(() =>
    layoutDay(shifts.value, props.roster.teams, date.value, tz.value),
);

const canDrag = computed(() => props.roster.can.manageShifts);

function percent(minutes: number): number {
    return (
        ((minutes - rangeStart.value) / (rangeEnd.value - rangeStart.value)) *
        100
    );
}

/** An hour of the grid; those past midnight carry a "+1" for the next day. */
function hourLabel(hour: number): string {
    const clock = formatTime(`${String(hour % 24).padStart(2, '0')}:00`);

    return hour >= 24 ? `${clock} +1` : clock;
}

/** A shift's true window on the displayed day, not clipped to it. */
function trueWindow(shift: Shift): { startMin: number; endMin: number } {
    return {
        startMin: minutesOnDay(shift.startsAt, date.value, tz.value),
        endMin: minutesOnDay(shift.endsAt, date.value, tz.value),
    };
}

function draggable(shift: Shift | undefined): boolean {
    return (
        canDrag.value &&
        shift !== undefined &&
        shift.state !== 'cancelled' &&
        optimistic.value[shift.id] === undefined
    );
}

type Drag = {
    pointerId: number;
    pointerType: string;
    mode: Mode;
    origin: { x: number; y: number };
    /** The shift's unclipped window and team when it was grabbed. */
    block: Block & { teamId: string };
    /** Where the block would land; null until the pointer has really moved. */
    preview: Span | null;
    /** False while a touch press waits out the long-press gate. */
    armed: boolean;
    timer: ReturnType<typeof setTimeout> | null;
    minutesPerPx: number;
    /** The window the drag may use: the displayed hours, widened to the shift itself. */
    lo: number;
    hi: number;
};

/** The one drag in progress, as in the seating editor. */
const drag = ref<Drag | null>(null);

/** A click follows the pointerup that ended a drag; that one does not open the editor. */
let swallowClickUntil = 0;

const laneTracks = new Map<string, HTMLElement>();

function trackRef(teamId: string) {
    return (el: unknown) => {
        if (el instanceof HTMLElement) {
            laneTracks.set(teamId, el);
        } else {
            laneTracks.delete(teamId);
        }
    };
}

function clearTimer(current: Drag | null): void {
    if (current?.timer) {
        clearTimeout(current.timer);
        current.timer = null;
    }
}

function endDrag(): void {
    clearTimer(drag.value);
    drag.value = null;
}

function onGrab(
    event: PointerEvent,
    mode: Mode,
    block: Block,
    teamId: string,
): void {
    const shift = shiftById.value.get(block.shiftId);

    if (!draggable(shift) || drag.value !== null) {
        return;
    }

    if (event.pointerType === 'mouse' && event.button !== 0) {
        return;
    }

    const track = laneTracks.get(teamId);
    const width = track?.getBoundingClientRect().width ?? 0;

    if (width === 0) {
        return;
    }

    const own = trueWindow(shift!);
    const current: Drag = {
        pointerId: event.pointerId,
        pointerType: event.pointerType,
        mode,
        origin: { x: event.clientX, y: event.clientY },
        block: { ...block, ...own, teamId },
        preview: null,
        armed: event.pointerType !== 'touch',
        timer: null,
        minutesPerPx: (rangeEnd.value - rangeStart.value) / width,
        lo: Math.min(rangeStart.value, own.startMin),
        hi: Math.max(rangeEnd.value, own.endMin),
    };

    if (!current.armed) {
        current.timer = setTimeout(() => {
            if (drag.value?.pointerId === current.pointerId) {
                drag.value.armed = true;
                drag.value.timer = null;
            }
        }, LONG_PRESS_MS);
    }

    drag.value = current;
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
}

/** Once a touch drag is armed, the finger moves the block, not the page. */
function onTouchMove(event: TouchEvent): void {
    if (drag.value?.armed && event.cancelable) {
        event.preventDefault();
    }
}

function laneAt(clientY: number): string | null {
    for (const [teamId, el] of laneTracks) {
        const rect = el.getBoundingClientRect();

        if (clientY >= rect.top && clientY < rect.bottom) {
            return teamId;
        }
    }

    return null;
}

function onPointerMove(event: PointerEvent): void {
    const current = drag.value;

    if (current === null || current.pointerId !== event.pointerId) {
        return;
    }

    const dx = event.clientX - current.origin.x;
    const dy = event.clientY - current.origin.y;
    const distance = Math.hypot(dx, dy);

    if (!current.armed) {
        // Still inside the long-press wait: a wander is a scroll, not a drag.
        if (distance > TOUCH_SLOP_PX) {
            endDrag();
        }

        return;
    }

    if (current.preview === null && distance < CLICK_SLOP_PX) {
        return;
    }

    const { block, mode } = current;
    const raw = dx * current.minutesPerPx;
    let next: { startMin: number; endMin: number };

    if (mode === 'move') {
        const delta = snapMinutes(block.startMin + raw) - block.startMin;
        next = clampMove(block, delta, current.lo, current.hi);
    } else {
        const edge = mode === 'start' ? block.startMin : block.endMin;
        const delta = snapMinutes(edge + raw) - edge;
        next = clampResize(block, mode, delta, current.lo, current.hi);
    }

    // A time a DST change skips (02:15 on the spring-forward Sunday) is not
    // offered: the preview shows the clock that exists, as the server saves it.
    next = {
        startMin: existingMinutes(date.value, next.startMin, tz.value),
        endMin: existingMinutes(date.value, next.endMin, tz.value),
    };

    if (next.endMin <= next.startMin) {
        return;
    }

    current.preview = {
        teamId:
            mode === 'move'
                ? (laneAt(event.clientY) ??
                  current.preview?.teamId ??
                  block.teamId)
                : block.teamId,
        ...next,
    };
}

function onPointerUp(event: PointerEvent): void {
    const current = drag.value;

    if (current === null || current.pointerId !== event.pointerId) {
        return;
    }

    endDrag();

    if (current.preview === null) {
        // No movement: the click that follows opens the editor.
        return;
    }

    // A touch drag fires no click at all, so the flag must not outlive this one.
    swallowClickUntil = performance.now() + 250;
    drop(current.block, current.preview);
}

function onPointerCancel(event: PointerEvent): void {
    if (drag.value?.pointerId === event.pointerId) {
        endDrag();
    }
}

function onOpen(shiftId: string): void {
    if (performance.now() < swallowClickUntil) {
        swallowClickUntil = 0;

        return;
    }

    const shift = props.roster.shifts.find((s) => s.id === shiftId);

    if (shift) {
        emit('edit', shift);
    }
}

/**
 * A reload that lands mid-drag (a push, a poll, a conflict refresh) replaces
 * the grid under the finger: `lostpointercapture` then never reaches it, so
 * the drag would stick. The fresh roster ends it.
 */
watch(
    () => props.roster,
    () => endDrag(),
);

onBeforeUnmount(() => {
    endDrag();
    laneTracks.clear();
});

const ask = useConfirm();

function revert(shiftId: string): void {
    const rest = { ...optimistic.value };
    delete rest[shiftId];
    optimistic.value = rest;
}

function hasAcceptedHelpers(shift: Shift): boolean {
    return shift.roles.some((role) =>
        role.assignments.some((assignment) => assignment.state === 'accepted'),
    );
}

function drop(block: Drag['block'], span: Span): void {
    const shift = props.roster.shifts.find((s) => s.id === block.shiftId);

    if (
        shift === undefined ||
        (span.teamId === block.teamId &&
            span.startMin === block.startMin &&
            span.endMin === block.endMin)
    ) {
        return;
    }

    const startsAt = toWallClock(date.value, span.startMin);
    const endsAt = toWallClock(date.value, span.endMin);

    optimistic.value = {
        ...optimistic.value,
        [shift.id]: {
            teamId: span.teamId,
            startsAt: toInstant(startsAt, tz.value) ?? shift.startsAt,
            endsAt: toInstant(endsAt, tz.value) ?? shift.endsAt,
        },
    };

    if (shift.state === 'published' && hasAcceptedHelpers(shift)) {
        void confirmMove(shift, span);

        return;
    }

    send(shift, span);
}

/** Declined or dismissed: the block goes back; confirmed: the move is sent. */
async function confirmMove(shift: Shift, span: Span): Promise<void> {
    const confirmed = await ask({
        title: trans('Move :title?', { title: shift.title }),
        body: trans('Helpers on this shift will see the new time.'),
        confirmLabel: trans('Move shift'),
        cancelLabel: trans('Keep'),
    });

    if (!confirmed) {
        revert(shift.id);

        return;
    }

    send(shift, span);
}

function send(shift: Shift, span: Span): void {
    actingShift.value = null;

    router.put(
        shiftsUpdate({ event: props.roster.event.id, shift: shift.id }).url,
        {
            teamId: span.teamId,
            title: shift.title,
            startsAt: toWallClock(date.value, span.startMin),
            endsAt: toWallClock(date.value, span.endMin),
            roles: shift.roles.map((role) => ({
                id: role.id,
                name: role.name,
                admissionRole: role.admissionRole,
                requiredHeadcount: role.requiredHeadcount,
            })),
            version: shift.version,
        },
        {
            preserveScroll: true,
            only: ['roster'],
            onError: (refused: Record<string, string>) => {
                revert(shift.id);
                toast.error(
                    refused.version ??
                        refused.shift ??
                        Object.values(refused)[0] ??
                        trans('The shift could not be moved.'),
                );

                if (refused.version) {
                    router.reload({ only: ['roster'] });
                }
            },
            // Success brought the fresh roster; a refusal or a failed
            // request puts the block back. Either way the preview ends.
            onFinish: () => revert(shift.id),
        },
    );
}

/** The drag preview, drawn in its target lane. */
const ghost = computed(() => {
    const current = drag.value;

    if (current?.preview == null) {
        return null;
    }

    const start = Math.max(current.preview.startMin, rangeStart.value);
    const end = Math.min(current.preview.endMin, rangeEnd.value);

    return {
        teamId: current.preview.teamId,
        left: percent(start),
        width: percent(end) - percent(start),
        label: `${hourMinute(current.preview.startMin)}–${hourMinute(current.preview.endMin)}`,
    };
});

function hourMinute(minutes: number): string {
    return formatTime(toWallClock(date.value, minutes).slice(11, 16));
}

function rangeOf(shiftId: string): string {
    const shift = shiftById.value.get(shiftId);

    return shift ? formatRange(shift.startsAt, shift.endsAt, tz.value) : '';
}

function handles(shiftId: string): { start: boolean; end: boolean } {
    const shift = shiftById.value.get(shiftId);

    if (shift === undefined) {
        return { start: false, end: false };
    }

    const own = trueWindow(shift);

    return {
        start: own.startMin >= rangeStart.value,
        end: own.endMin <= rangeEnd.value,
    };
}

const gridStyle = computed(() => ({
    gridTemplateColumns: `8rem repeat(${hours.value.length}, minmax(3rem, 1fr))`,
    '--timeline-row': '3rem',
}));

const trackStyle = computed(() => ({
    gridColumn: `2 / span ${hours.value.length}`,
    backgroundImage:
        'linear-gradient(to right, var(--color-border) 1px, transparent 1px)',
    backgroundSize: `calc(100% / ${hours.value.length}) 100%`,
}));
</script>

<template>
    <div class="flex flex-col gap-4" data-test="roster-timeline">
        <div class="flex flex-wrap gap-1" role="group" :aria-label="$t('Day')">
            <Button
                v-for="day in days"
                :key="day.date"
                type="button"
                size="sm"
                :variant="day.date === date ? 'secondary' : 'ghost'"
                :aria-pressed="day.date === date"
                :data-test="`timeline-day-${day.date}`"
                @click="date = day.date"
            >
                {{ day.label }}
            </Button>
        </div>

        <p v-if="canDrag" class="text-sm text-text-muted">
            {{
                $t(
                    'Drag a shift to move it, or its edges to change its times. Enter opens the editor.',
                )
            }}
        </p>

        <p class="text-sm text-text-muted" data-test="timeline-night-hint">
            {{
                $t(
                    'The grid runs until 06:00 the next morning so night shifts stay in view. Longer shifts are set in the editor.',
                )
            }}
        </p>

        <div class="overflow-x-auto rounded-lg border border-border">
            <div
                class="grid min-w-max"
                :style="gridStyle"
                @pointermove="onPointerMove"
                @pointerup="onPointerUp"
                @pointercancel="onPointerCancel"
                @lostpointercapture="onPointerCancel"
            >
                <div
                    class="sticky left-0 z-10 border-b border-border bg-surface"
                    aria-hidden="true"
                />
                <div
                    v-for="hour in hours"
                    :key="hour"
                    class="border-b border-l border-border px-1 py-1 text-xs text-text-muted tabular-nums"
                    aria-hidden="true"
                >
                    {{ hourLabel(hour) }}
                </div>

                <template v-for="lane in lanes" :key="lane.teamId">
                    <div
                        class="sticky left-0 z-10 flex items-center border-b border-border bg-surface px-3 text-sm font-medium"
                        :data-test="`timeline-lane-${lane.teamId}`"
                    >
                        {{ lane.teamName }}
                    </div>
                    <div
                        :ref="trackRef(lane.teamId)"
                        class="relative border-b border-border"
                        :class="{
                            'bg-subtle': ghost?.teamId === lane.teamId,
                        }"
                        :style="[
                            trackStyle,
                            {
                                height: `calc(${Math.max(lane.rows.length, 1)} * var(--timeline-row))`,
                            },
                        ]"
                    >
                        <template
                            v-for="(row, rowIndex) in lane.rows"
                            :key="rowIndex"
                        >
                            <TimelineBlock
                                v-for="block in row.blocks"
                                :key="block.shiftId"
                                :block="block"
                                :team-name="lane.teamName"
                                :left="
                                    percent(
                                        Math.max(block.startMin, rangeStart),
                                    )
                                "
                                :width="
                                    percent(Math.min(block.endMin, rangeEnd)) -
                                    percent(
                                        Math.max(block.startMin, rangeStart),
                                    )
                                "
                                :row="rowIndex"
                                :range="rangeOf(block.shiftId)"
                                :draggable="
                                    draggable(shiftById.get(block.shiftId))
                                "
                                :start-handle="handles(block.shiftId).start"
                                :end-handle="handles(block.shiftId).end"
                                :dimmed="
                                    drag?.block.shiftId === block.shiftId &&
                                    drag.preview !== null
                                "
                                @grab="
                                    (event: PointerEvent, mode: Mode) =>
                                        onGrab(event, mode, block, lane.teamId)
                                "
                                @touchmove="onTouchMove"
                                @open="onOpen(block.shiftId)"
                            />
                        </template>
                        <div
                            v-if="ghost && ghost.teamId === lane.teamId"
                            class="pointer-events-none absolute flex items-center rounded-md border-2 border-dashed border-ring bg-surface/80 px-2 text-xs tabular-nums"
                            :style="{
                                left: `${ghost.left}%`,
                                width: `${ghost.width}%`,
                                top: '0.25rem',
                                height: 'calc(var(--timeline-row) - 0.5rem)',
                            }"
                            aria-hidden="true"
                            data-test="timeline-ghost"
                        >
                            {{ ghost.label }}
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>
</template>

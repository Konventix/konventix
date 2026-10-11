import { onBeforeUnmount, ref, watch } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import {
    clampMove,
    clampResize,
    existingMinutes,
    snapMinutes,
} from './timeline';
import type { Block } from './timeline';

type Shift = Konventix.Staffing.Data.RosterShiftData;

export type DragMode = 'move' | 'start' | 'end';
export type Span = { teamId: string; startMin: number; endMin: number };

export type Drag = {
    pointerId: number;
    pointerType: string;
    mode: DragMode;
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

const LONG_PRESS_MS = 300;
const TOUCH_SLOP_PX = 6;
const CLICK_SLOP_PX = 4;

/**
 * The pointer side of the roster timeline (design §4.1): one drag at a time,
 * a mouse drag starting at once and a touch drag after a 300 ms press that
 * has not wandered more than 6px, so a swipe over the grid still scrolls the
 * page. The composable owns the drag state and the lane lookup; what a drop
 * means (confirm, send, revert) stays with the caller.
 *
 * `reset` is a value that changes when the grid is replaced under the finger
 * (a push, a poll, a conflict refresh): `lostpointercapture` then never
 * reaches the new grid, so the fresh value ends the drag instead.
 */
export function useTimelineDrag(options: {
    date: Ref<string>;
    tz: ComputedRef<string>;
    rangeStart: ComputedRef<number>;
    rangeEnd: ComputedRef<number>;
    reset: () => unknown;
    shiftById: ComputedRef<Map<string, Shift>>;
    draggable: (shift: Shift | undefined) => boolean;
    trueWindow: (shift: Shift) => { startMin: number; endMin: number };
    onDrop: (block: Drag['block'], span: Span) => void;
}) {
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
        mode: DragMode,
        block: Block,
        teamId: string,
    ): void {
        const shift = options.shiftById.value.get(block.shiftId);

        if (!options.draggable(shift) || drag.value !== null) {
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

        const own = options.trueWindow(shift!);
        const current: Drag = {
            pointerId: event.pointerId,
            pointerType: event.pointerType,
            mode,
            origin: { x: event.clientX, y: event.clientY },
            block: { ...block, ...own, teamId },
            preview: null,
            armed: event.pointerType !== 'touch',
            timer: null,
            minutesPerPx:
                (options.rangeEnd.value - options.rangeStart.value) / width,
            lo: Math.min(options.rangeStart.value, own.startMin),
            hi: Math.max(options.rangeEnd.value, own.endMin),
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
            startMin: existingMinutes(
                options.date.value,
                next.startMin,
                options.tz.value,
            ),
            endMin: existingMinutes(
                options.date.value,
                next.endMin,
                options.tz.value,
            ),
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
        options.onDrop(current.block, current.preview);
    }

    function onPointerCancel(event: PointerEvent): void {
        if (drag.value?.pointerId === event.pointerId) {
            endDrag();
        }
    }

    /** True once for the click that follows a drag; that click opens nothing. */
    function swallowClick(): boolean {
        if (performance.now() < swallowClickUntil) {
            swallowClickUntil = 0;

            return true;
        }

        return false;
    }

    watch(options.reset, () => endDrag());

    onBeforeUnmount(() => {
        endDrag();
        laneTracks.clear();
    });

    return {
        drag,
        trackRef,
        onGrab,
        onTouchMove,
        onPointerMove,
        onPointerUp,
        onPointerCancel,
        swallowClick,
        endDrag,
    };
}

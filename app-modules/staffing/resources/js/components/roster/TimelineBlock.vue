<script setup lang="ts">
import { computed } from 'vue';
import { coverageTone } from '../../lib/roster';
import type { Block } from '../../lib/timeline';

type Mode = 'move' | 'start' | 'end';

/**
 * One shift on the timeline (design §4.1): its title and "filled /
 * required", the left edge tinted by coverage. A button, so a keyboard
 * reaches the editor with Enter; a pointer grabs the body to move it or an
 * 8px edge handle to change a time. The drag itself belongs to
 * `RosterTimeline`, which owns the one drag state.
 */
const props = defineProps<{
    block: Block;
    /** Read out after the title: the lane's team is only drawn, not named, on the block. */
    teamName: string;
    /** Position inside the lane track, in percent of the displayed hours. */
    left: number;
    width: number;
    row: number;
    /** Shown on the block and read out with it: the time on the event's clock. */
    range: string;
    draggable: boolean;
    /** False where the block is clipped at the day's edge: no handle there. */
    startHandle: boolean;
    endHandle: boolean;
    /** The block being dragged stays put, dimmed, under its preview. */
    dimmed: boolean;
}>();

const emit = defineEmits<{
    grab: [PointerEvent, Mode];
    open: [];
    touchmove: [TouchEvent];
}>();

const style = computed(() => ({
    left: `${props.left}%`,
    width: `${props.width}%`,
    top: `calc(${props.row} * var(--timeline-row) + 0.25rem)`,
    height: 'calc(var(--timeline-row) - 0.5rem)',
}));

function grab(event: PointerEvent, mode: Mode): void {
    if (!props.draggable) {
        return;
    }

    event.stopPropagation();
    emit('grab', event, mode);
}
</script>

<template>
    <button
        type="button"
        class="absolute flex min-w-0 flex-col justify-center overflow-hidden rounded-md border border-l-4 border-border bg-surface px-2 text-left text-xs select-none hover:bg-subtle focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        :class="[
            coverageTone(block.coverage as Parameters<typeof coverageTone>[0]),
            { 'cursor-grab': draggable, 'opacity-40': dimmed },
        ]"
        :style="style"
        :data-test="`timeline-block-${block.shiftId}`"
        @pointerdown="grab($event, 'move')"
        @touchmove="emit('touchmove', $event)"
        @contextmenu="draggable && $event.preventDefault()"
        @click="emit('open')"
    >
        <span class="truncate font-medium"
            >{{ block.title
            }}<span class="sr-only"> · {{ teamName }}</span></span
        >
        <span class="truncate text-text-muted tabular-nums">
            {{ range }} · {{ block.filled }} / {{ block.required }}
            <span class="sr-only">{{ $t('slots filled') }}</span>
        </span>
        <span
            v-if="draggable && startHandle"
            class="absolute inset-y-0 left-0 w-2 cursor-ew-resize"
            aria-hidden="true"
            data-test="timeline-handle-start"
            @pointerdown="grab($event, 'start')"
        />
        <span
            v-if="draggable && endHandle"
            class="absolute inset-y-0 right-0 w-2 cursor-ew-resize"
            aria-hidden="true"
            data-test="timeline-handle-end"
            @pointerdown="grab($event, 'end')"
        />
    </button>
</template>

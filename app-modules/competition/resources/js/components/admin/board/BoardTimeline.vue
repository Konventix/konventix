<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { formatDateTime } from '@/lib/datetime';
import type { AxisRange, Zoom } from './boardAxis';
import { bandGeometry, canvasWidth, rangeOf, xFor } from './boardAxis';
import BoardAxisHeader from './BoardAxisHeader.vue';
import BoardRow from './BoardRow.vue';
import DemandRows from './DemandRows.vue';

/**
 * The timeline (board design §7.2): the event's hours on its wall clock,
 * pause bands across every row (stop hatched, slow lighter), the now cursor,
 * and one row per competition. The canvas widens with the zoom; the page
 * scrolls it horizontally and keeps the position in the URL hash.
 */
type Board = Konventix.Competition.Data.BoardData;
type Block = Konventix.Competition.Data.BoardBlockData;
type Row = Konventix.Competition.Data.BoardRowData;

const props = defineProps<{ board: Board; zoom: Zoom; canDrag: boolean }>();

const emit = defineEmits<{
    open: [block: Block, row: Row];
    move: [block: Block, deltaPx: number, range: AxisRange, width: number];
    resize: [block: Block, deltaPx: number, range: AxisRange, width: number];
    pauses: [];
    scrolled: [at: number];
}>();

const viewport = ref<HTMLElement | null>(null);
const viewportWidth = ref(1200);
const now = ref(Date.now());
let observer: ResizeObserver | null = null;
let clock: ReturnType<typeof setInterval> | null = null;

const range = computed(() => rangeOf(props.board.startsAt, props.board.endsAt));
const width = computed(() =>
    canvasWidth(
        range.value,
        props.zoom,
        Math.max(320, viewportWidth.value - 256),
    ),
);

onMounted(() => {
    if (viewport.value !== null) {
        observer = new ResizeObserver(
            ([entry]) => (viewportWidth.value = entry.contentRect.width),
        );
        observer.observe(viewport.value);
    }

    clock = setInterval(() => (now.value = Date.now()), 30_000);
});

onBeforeUnmount(() => {
    observer?.disconnect();

    if (clock !== null) {
        clearInterval(clock);
    }
});

function scrolled(): void {
    if (viewport.value !== null) {
        emit(
            'scrolled',
            range.value.start +
                (viewport.value.scrollLeft / width.value) *
                    (range.value.end - range.value.start),
        );
    }
}

defineExpose({
    scrollTo(at: number): void {
        viewport.value?.scrollTo({ left: xFor(at, range.value, width.value) });
    },
});
</script>

<template>
    <div
        ref="viewport"
        class="relative overflow-x-auto rounded-xl border border-border bg-surface"
        @scroll.passive="scrolled"
    >
        <div class="relative" :style="{ width: `${width + 256}px` }">
            <div class="flex">
                <button
                    type="button"
                    class="sticky left-0 z-20 w-64 shrink-0 border-r border-b border-border bg-surface p-2 text-left text-sm underline-offset-4 hover:underline"
                    @click="emit('pauses')"
                >
                    {{ $t('Pauses') }}
                </button>
                <BoardAxisHeader
                    :range="range"
                    :width="width"
                    :zone="props.board.timezone"
                />
            </div>

            <div
                class="pointer-events-none absolute inset-y-0 left-64"
                :style="{ width: `${width}px` }"
                aria-hidden="true"
            >
                <template v-for="pause in props.board.pauses" :key="pause.id">
                    <div
                        v-if="
                            bandGeometry(
                                pause.startsAt,
                                pause.endsAt,
                                range,
                                width,
                            )
                        "
                        class="absolute inset-y-0 border-x"
                        :class="
                            pause.kind === 'stop'
                                ? 'border-dashed border-danger bg-surface-muted'
                                : 'border-border bg-surface-muted/60'
                        "
                        :style="{
                            left: `${bandGeometry(pause.startsAt, pause.endsAt, range, width)!.left}px`,
                            width: `${bandGeometry(pause.startsAt, pause.endsAt, range, width)!.width}px`,
                        }"
                    >
                        <span
                            class="block truncate px-1 pt-11 text-[10px] text-text-muted"
                            >{{ pause.label }}</span
                        >
                    </div>
                </template>
                <div
                    v-if="now > range.start && now < range.end"
                    class="absolute inset-y-0 w-px bg-danger"
                    :style="{ left: `${xFor(now, range, width)}px` }"
                >
                    <!-- datetime-raw: now — the viewer's clock, printed on the event's wall clock -->
                    <span
                        class="absolute top-0 ml-1 rounded bg-danger px-1 text-[10px] text-danger-contrast"
                    >
                        {{
                            formatDateTime(new Date(now).toISOString(), {
                                dateStyle: undefined,
                                timeStyle: undefined,
                                timeZone: props.board.timezone ?? undefined,
                                hour: '2-digit',
                                minute: '2-digit',
                            })
                        }}
                    </span>
                </div>
            </div>

            <BoardRow
                v-for="row in props.board.rows"
                :key="row.competitionId"
                :row="row"
                :range="range"
                :width="width"
                :can-drag="props.canDrag"
                :zone="props.board.timezone"
                @open="(block) => emit('open', block, row)"
                @move="
                    (block, delta) => emit('move', block, delta, range, width)
                "
                @resize="
                    (block, delta) => emit('resize', block, delta, range, width)
                "
            />

            <DemandRows
                :demand="props.board.demand"
                :range="range"
                :width="width"
                :box-minutes="props.board.boxMinutes"
            />
        </div>
    </div>
</template>

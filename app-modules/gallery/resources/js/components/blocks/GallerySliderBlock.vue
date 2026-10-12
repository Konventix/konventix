<script setup lang="ts">
/**
 * The "Gallery slider" page block (#412): a large image with previous/next,
 * a dot bar of at most ten dots (a window that slides with the active dot,
 * first/last arrows at its ends) and an optional pausable autoplay. Renders
 * nothing unless `GallerySliderBlock::resolve()` found slides for this viewer
 * (D-GAL-08). Autoplay pauses on hover, on focus inside and by button, and
 * never starts under `prefers-reduced-motion`. A swipe counts for touch and
 * pen only, so a mouse drag still selects and drags normally. The live region
 * announces a slide only when the visitor changed it, not on autoplay ticks
 * (ADR-0055). The markup is server-rendered; timers and media queries start
 * on mount.
 */
import {
    ChevronLeft,
    ChevronRight,
    ChevronsLeft,
    ChevronsRight,
    Pause,
    Play,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { createAutoplay } from '../../lib/autoplay';
import { MAX_DOTS, dotWindow, stepSlide } from '../../lib/dotWindow';
import { actionForKey, swipeAction } from '../../lib/galleryNav';

/**
 * Spelled out because the Vue compiler cannot resolve the generated global
 * `GallerySliderResolvedData` as a props type; `vue-tsc` keeps it in step
 * through the assignment below.
 */
const props = defineProps<{
    found: boolean;
    galleryName: string | null;
    galleryUrl: string | null;
    slides: Konventix.Gallery.Data.Blocks.SlideData[];
    autoplay: boolean;
    intervalSeconds: number;
    showCaptions: boolean;
    showGalleryLink: boolean;
}>();

const _typeCheck: Konventix.Gallery.Data.Blocks.GallerySliderResolvedData =
    props;
void _typeCheck;

const active = ref(0);
const announcement = ref('');
const running = ref(false);
const pausedByButton = ref(false);
const reducedMotion = ref(false);
let motionQuery: MediaQueryList | null = null;
let clearTimer: ReturnType<typeof setTimeout> | null = null;

const count = computed(() => props.slides.length);
const slide = computed(() => props.slides[active.value] ?? null);
const visibleDots = computed(() => {
    const { start, end } = dotWindow(active.value, count.value);

    return Array.from({ length: end - start + 1 }, (_, i) => start + i);
});
const hasOverflow = computed(() => count.value > MAX_DOTS);

const autoplayControl = createAutoplay(
    () => {
        active.value = stepSlide(active.value, count.value, 1);
    },
    (value) => {
        running.value = value;
    },
);

watch(
    [() => props.autoplay && count.value > 1, () => props.intervalSeconds],
    ([enabled, intervalSeconds]) =>
        autoplayControl.configure({ enabled, intervalSeconds }),
    { immediate: true },
);

watch(pausedByButton, (value) => autoplayControl.setPaused(value));

function label(index: number): string {
    return trans('Image :n of :total', {
        n: String(index + 1),
        total: String(count.value),
    });
}

/** A visitor-initiated change: announced, then cleared once it was read. */
function go(index: number): void {
    active.value = Math.min(Math.max(index, 0), count.value - 1);
    announcement.value = label(active.value);

    if (clearTimer !== null) {
        clearTimeout(clearTimer);
    }

    clearTimer = setTimeout(() => {
        announcement.value = '';
    }, 1500);
}

function step(delta: -1 | 1): void {
    go(stepSlide(active.value, count.value, delta));
}

function syncMotion(): void {
    reducedMotion.value = motionQuery?.matches ?? false;
    autoplayControl.setReducedMotion(reducedMotion.value);
}

onMounted(() => {
    motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    syncMotion();
    motionQuery.addEventListener('change', syncMotion);
    autoplayControl.mount();
});

onBeforeUnmount(() => {
    autoplayControl.unmount();
    motionQuery?.removeEventListener('change', syncMotion);

    if (clearTimer !== null) {
        clearTimeout(clearTimer);
    }
});

/** Only a real mouse hovers; a touch tap's emulated enter must not pause. */
function onPointerEnter(event: PointerEvent): void {
    if (event.pointerType === 'mouse') {
        autoplayControl.setHovered(true);
    }
}

function onPointerLeave(): void {
    autoplayControl.setHovered(false);
}

/** Keyboard focus pauses; a focus a mouse click gave a button does not. */
function onFocusin(event: FocusEvent): void {
    let visible = true;

    try {
        visible = (event.target as HTMLElement).matches(':focus-visible');
    } catch {
        // Old engines: pause, the safe side.
    }

    if (visible) {
        autoplayControl.setFocused(true);
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (
        event.defaultPrevented ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        event.target !== event.currentTarget
    ) {
        return;
    }

    const action = actionForKey(event.key, event.target as HTMLElement);

    if (action === 'previous' || action === 'next') {
        event.preventDefault();
        step(action === 'next' ? 1 : -1);
    }
}

let origin: { x: number; y: number } | null = null;

function onPointerDown(event: PointerEvent): void {
    origin =
        event.pointerType === 'touch' || event.pointerType === 'pen'
            ? { x: event.clientX, y: event.clientY }
            : null;
}

function onPointerUp(event: PointerEvent): void {
    if (origin === null) {
        return;
    }

    const action = swipeAction(
        event.clientX - origin.x,
        event.clientY - origin.y,
    );

    origin = null;

    if (action !== null) {
        step(action === 'next' ? 1 : -1);
    }
}

function onFocusout(event: FocusEvent): void {
    const section = event.currentTarget as HTMLElement;

    if (!section.contains(event.relatedTarget as Node | null)) {
        autoplayControl.setFocused(false);
    }
}
</script>

<template>
    <section
        v-if="found && slides.length > 0"
        :aria-roledescription="$t('carousel')"
        :aria-label="galleryName ?? undefined"
        tabindex="0"
        class="flex flex-col gap-3 rounded-controls focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        @pointerenter="onPointerEnter"
        @pointerleave="onPointerLeave"
        @pointercancel="onPointerLeave"
        @focusin="onFocusin"
        @focusout="onFocusout"
        @keydown="onKeydown"
    >
        <div
            class="relative touch-pan-y overflow-hidden rounded-controls bg-surface-muted"
            role="group"
            :aria-roledescription="$t('slide')"
            :aria-label="label(active)"
            @pointerdown="onPointerDown"
            @pointerup="onPointerUp"
            @pointercancel="origin = null"
        >
            <img
                v-if="slide"
                :key="slide.id"
                :src="slide.url"
                :alt="slide.alt"
                decoding="async"
                class="max-h-[70vh] w-full object-contain select-none"
                draggable="false"
            />
            <template v-if="slides.length > 1">
                <button
                    type="button"
                    class="absolute top-1/2 left-2 flex size-10 -translate-y-1/2 items-center justify-center rounded-full bg-surface/80 text-text focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :aria-label="$t('Previous image')"
                    @click="step(-1)"
                >
                    <ChevronLeft class="size-5" aria-hidden="true" />
                </button>
                <button
                    type="button"
                    class="absolute top-1/2 right-2 flex size-10 -translate-y-1/2 items-center justify-center rounded-full bg-surface/80 text-text focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :aria-label="$t('Next image')"
                    @click="step(1)"
                >
                    <ChevronRight class="size-5" aria-hidden="true" />
                </button>
            </template>
        </div>

        <p
            v-if="showCaptions && slide?.caption"
            class="text-center text-sm text-text-muted"
        >
            {{ slide.caption }}
        </p>

        <div
            v-if="slides.length > 1"
            class="flex flex-wrap items-center justify-center gap-2"
        >
            <button
                v-if="hasOverflow"
                type="button"
                class="flex size-8 items-center justify-center rounded-full text-text hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-40"
                :disabled="active === 0"
                :aria-label="$t('First image')"
                @click="go(0)"
            >
                <ChevronsLeft class="size-4" aria-hidden="true" />
            </button>
            <div class="flex items-center gap-1">
                <button
                    v-for="index in visibleDots"
                    :key="index"
                    type="button"
                    class="flex size-8 items-center justify-center rounded-full focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :aria-label="label(index)"
                    :aria-current="index === active ? 'true' : undefined"
                    @click="go(index)"
                >
                    <span
                        class="size-2.5 rounded-full"
                        :class="
                            index === active ? 'bg-text' : 'bg-text-muted/40'
                        "
                    />
                </button>
            </div>
            <button
                v-if="hasOverflow"
                type="button"
                class="flex size-8 items-center justify-center rounded-full text-text hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-40"
                :disabled="active === slides.length - 1"
                :aria-label="$t('Last image')"
                @click="go(slides.length - 1)"
            >
                <ChevronsRight class="size-4" aria-hidden="true" />
            </button>
            <button
                v-if="autoplay && !reducedMotion"
                type="button"
                class="flex size-8 items-center justify-center rounded-full text-text hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                :aria-pressed="pausedByButton"
                :aria-label="
                    pausedByButton
                        ? $t('Play slideshow')
                        : $t('Pause slideshow')
                "
                @click="pausedByButton = !pausedByButton"
            >
                <Play v-if="pausedByButton" class="size-4" aria-hidden="true" />
                <Pause v-else class="size-4" aria-hidden="true" />
            </button>
        </div>

        <a
            v-if="showGalleryLink && galleryUrl"
            :href="galleryUrl"
            class="self-center text-sm text-text underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            {{ $t('Open the gallery') }}
        </a>

        <p
            class="sr-only"
            :aria-live="running ? 'off' : 'polite'"
            aria-atomic="true"
        >
            {{ announcement }}
        </p>
    </section>
</template>

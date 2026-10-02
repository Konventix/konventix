<script setup lang="ts">
import { ChevronLeft, ChevronRight, Flag, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import ReactionController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReactionController';
import ReportController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReportController';
import CommentThread from '@/components/interactions/CommentThread.vue';
import LikeButton from '@/components/interactions/LikeButton.vue';
import ReportDialog from '@/components/interactions/ReportDialog.vue';
import { swipeAction } from '../lib/galleryNav';

/**
 * The expanded panel (spec §6): the large image, previous/next, like,
 * report, caption, then the comments. Below md it is a full-screen view
 * (swipe steps, comments under the image); from md up it sits in the
 * grid's panel row. Focus moves to the heading on mount so keyboard and
 * screen-reader users land in the panel.
 */
const props = defineProps<{
    expanded: Konventix.Gallery.Data.ExpandedImageData;
}>();

const emit = defineEmits<{
    previous: [];
    next: [];
    close: [];
    modal: [on: boolean];
}>();

const heading = ref<HTMLElement | null>(null);
const reporting = ref(false);
let start: { x: number; y: number } | null = null;

const subject = {
    module: props.expanded.interactions.module,
    type: props.expanded.interactions.type,
    id: props.expanded.interactions.id,
};

const position = trans('Image :n of :total', {
    n: String(props.expanded.image.position),
    total: String(props.expanded.total),
});

const modal = ref(false);
let query: MediaQueryList | null = null;

function syncModal(): void {
    modal.value = query?.matches ?? false;
    document.body.style.overflow = modal.value ? 'hidden' : '';
    emit('modal', modal.value);
}

onMounted(() => {
    heading.value?.focus();
    query = window.matchMedia('(max-width: 767px)');
    query.addEventListener('change', syncModal);
    syncModal();
});

onBeforeUnmount(() => {
    query?.removeEventListener('change', syncModal);
    document.body.style.overflow = '';
    emit('modal', false);
});

function onDown(event: PointerEvent): void {
    if (event.pointerType === 'mouse') {
        return;
    }

    start = { x: event.clientX, y: event.clientY };
}

function onUp(event: PointerEvent): void {
    if (start === null) {
        return;
    }

    const action = swipeAction(
        event.clientX - start.x,
        event.clientY - start.y,
    );
    start = null;

    if (action === 'next' && props.expanded.nextId !== null) {
        emit('next');
    } else if (action === 'previous' && props.expanded.previousId !== null) {
        emit('previous');
    }
}

const navButton =
    'inline-flex items-center justify-center rounded-controls edge-controls border-border p-2 text-text hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-40';
</script>

<template>
    <section
        data-gallery-panel
        :role="modal ? 'dialog' : undefined"
        :aria-modal="modal ? 'true' : undefined"
        :aria-label="position"
        class="fixed inset-0 z-50 overflow-y-auto bg-surface text-text md:static md:z-auto md:overflow-visible md:rounded-surfaces-panel md:edge-surfaces md:border-border"
    >
        <div class="mx-auto flex max-w-5xl flex-col gap-4 p-4">
            <div class="flex items-center justify-end gap-2">
                <h2 ref="heading" tabindex="-1" class="sr-only">
                    {{ expanded.image.caption ?? position }}
                </h2>
                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        :class="navButton"
                        :disabled="expanded.previousId === null"
                        :aria-label="$t('Previous image')"
                        @click="emit('previous')"
                    >
                        <ChevronLeft class="size-4" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        :class="navButton"
                        :disabled="expanded.nextId === null"
                        :aria-label="$t('Next image')"
                        @click="emit('next')"
                    >
                        <ChevronRight class="size-4" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        :class="navButton"
                        :aria-label="$t('Close image')"
                        @click="emit('close')"
                    >
                        <X class="size-4" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <div
                class="flex touch-pan-y justify-center"
                @pointerdown="onDown"
                @pointerup="onUp"
            >
                <img
                    :src="expanded.image.largeUrl"
                    :alt="expanded.image.alt"
                    class="max-h-[80vh] max-w-full object-contain"
                />
            </div>

            <div class="flex items-center gap-2">
                <LikeButton
                    :url="{
                        store: ReactionController.storeSubject(subject).url,
                        destroy: ReactionController.destroySubject(subject).url,
                    }"
                    :count="expanded.interactions.reactionCount"
                    :reacted="expanded.interactions.hasReacted"
                    :can-react="expanded.interactions.canReact"
                    :label="position"
                />
                <button
                    v-if="expanded.interactions.canReport"
                    type="button"
                    class="inline-flex items-center gap-1 rounded-controls px-2 py-1 text-sm text-text-muted hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    @click="reporting = true"
                >
                    <Flag class="size-4" aria-hidden="true" />
                    {{ $t('Report') }}
                </button>
            </div>

            <p v-if="expanded.image.caption" class="text-text">
                {{ expanded.image.caption }}
            </p>

            <CommentThread
                v-if="expanded.interactions.comments !== null"
                :key="expanded.image.id"
                :subject="subject"
                :initial="expanded.interactions.comments"
            />
        </div>

        <ReportDialog
            :open="reporting"
            :url="ReportController.subject(subject).url"
            :excerpt="expanded.image.caption ?? expanded.image.alt"
            @close="reporting = false"
        />
    </section>
</template>

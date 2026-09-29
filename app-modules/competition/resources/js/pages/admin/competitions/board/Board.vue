<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { board as boardRoute } from '@/routes/admin/competitions';
import type { Zoom } from '../../../../components/admin/board/boardAxis';
import {
    hashFor,
    parseHash,
} from '../../../../components/admin/board/boardAxis';
import {
    slackChip,
    slackClass,
} from '../../../../components/admin/board/boardLabels';
import BoardTimeline from '../../../../components/admin/board/BoardTimeline.vue';
import { useBoardFeed } from '../../../../components/admin/board/useBoardFeed';

/**
 * The competition board (board design §7, D-CMP-30): one row per
 * competition, one block per stage, the event's hours with its pauses.
 * Below ~1024 px it shows the rows with their slack chips only (§7.5).
 * Task 23 adds the block modal, the pause editor and the drags.
 */
const props = defineProps<{ page: Konventix.Competition.Data.BoardPageData }>();

const zoom = ref<Zoom>('event');
const box = ref(props.page.boxMinutes);
const wide = ref(true);
const timeline = ref<InstanceType<typeof BoardTimeline> | null>(null);
const feed =
    props.page.board === null
        ? null
        : useBoardFeed(props.page.board, () => box.value);
const board = computed(() => feed?.board.value ?? null);

onMounted(() => {
    wide.value = window.matchMedia('(min-width: 1024px)').matches;
    const { zoom: fromHash, at } = parseHash(window.location.hash);
    zoom.value = fromHash;

    if (at !== null) {
        requestAnimationFrame(() => timeline.value?.scrollTo(at));
    }
});

function remember(at: number): void {
    history.replaceState(
        history.state,
        '',
        `${window.location.pathname}${window.location.search}${hashFor(zoom.value, at)}`,
    );
}

function choose(eventId: string): void {
    router.get(boardRoute().url, { event: eventId, box: box.value });
}

const zooms: Zoom[] = ['event', 'day', 'six-hours'];

/**
 * Translated per zoom (TranslationCatalogTest wants a literal `trans()` call
 * for every catalog key, not a dynamic `$t(option.label)` lookup).
 */
function zoomLabel(value: Zoom): string {
    switch (value) {
        case 'day':
            return trans('One day');
        case 'six-hours':
            return trans('Six hours');
        default:
            return trans('Whole event');
    }
}
</script>

<template>
    <Head :title="$t('Competition board')" />

    <div class="flex w-full flex-col gap-4 p-4">
        <Heading
            as="h1"
            :title="$t('Competition board')"
            :description="board ? board.eventName : $t('Choose an event')"
        />

        <div class="flex flex-wrap items-end gap-4 text-sm">
            <label class="flex items-center gap-2">
                <span>{{ $t('Event') }}</span>
                <select
                    class="rounded-md border border-border bg-surface px-2 py-1"
                    :value="props.page.selectedEventId ?? ''"
                    @change="choose(($event.target as HTMLSelectElement).value)"
                >
                    <option value="" disabled>
                        {{ $t('Choose an event') }}
                    </option>
                    <option
                        v-for="event in props.page.events"
                        :key="event.id"
                        :value="event.id"
                    >
                        {{ event.name }}
                    </option>
                </select>
            </label>

            <div
                v-if="board && wide"
                class="flex gap-1"
                role="group"
                :aria-label="$t('Zoom')"
            >
                <button
                    v-for="option in zooms"
                    :key="option"
                    type="button"
                    class="rounded-md border border-border px-3 py-1"
                    :class="
                        zoom === option
                            ? 'bg-accent text-on-accent'
                            : 'bg-surface text-text'
                    "
                    :aria-pressed="zoom === option"
                    @click="zoom = option"
                >
                    {{ zoomLabel(option) }}
                </button>
            </div>

            <span v-if="feed" class="text-xs text-text-muted" role="status">
                {{
                    feed.push.value === 'up'
                        ? $t('Live')
                        : $t('Refreshing every minute')
                }}
            </span>
        </div>

        <template v-if="board">
            <BoardTimeline
                v-if="wide"
                ref="timeline"
                :board="board"
                :zoom="zoom"
                :can-drag="false"
                @scrolled="remember"
            />

            <ul v-else class="flex flex-col gap-2">
                <li
                    v-for="row in board.rows"
                    :key="row.competitionId"
                    class="flex items-center justify-between rounded-md border border-border p-2 text-sm"
                >
                    <span>{{ row.name }}</span>
                    <span
                        v-if="row.slackMinutes !== null"
                        class="rounded px-1.5 font-mono"
                        :class="slackClass(row.slackState)"
                        >{{ slackChip(row.slackMinutes) }}</span
                    >
                </li>
            </ul>
        </template>
    </div>
</template>

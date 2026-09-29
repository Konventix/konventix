<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import { board as boardRoute } from '@/routes/admin/competitions';
import BlockModal from '../../../../components/admin/board/BlockModal.vue';
import type { BoardTab } from '../../../../components/admin/board/BlockModal.vue';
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
import LensDrawer from '../../../../components/admin/board/LensDrawer.vue';
import PauseEditor from '../../../../components/admin/board/PauseEditor.vue';
import { useBoardFeed } from '../../../../components/admin/board/useBoardFeed';
import { usePendingPlans } from '../../../../components/admin/board/usePendingPlans';

/**
 * The competition board (board design §7, D-CMP-30): one row per
 * competition, one block per stage, the event's hours with its pauses.
 * Below ~1024 px it shows the rows with their slack chips only (§7.5).
 * Task 23 adds the block modal, the pause editor and the drags.
 */
const props = defineProps<{ page: Konventix.Competition.Data.BoardPageData }>();

type Block = Konventix.Competition.Data.BoardBlockData;
type Row = Konventix.Competition.Data.BoardRowData;

const inertiaPage = usePage();

// A refused plan/pause/desk write (ruling 17) comes back on `desk` (see
// `AnswersTheDesk`), the same key `Desk.vue` reads — shown above everything
// else, since none of the board's own writes are scoped to a single visible
// panel.
const deskError = computed(
    () => (inertiaPage.props.errors as Record<string, string | undefined>).desk,
);

const zoom = ref<Zoom>('event');
const box = ref(props.page.boxMinutes);
const wide = ref(true);
const timeline = ref<InstanceType<typeof BoardTimeline> | null>(null);
const feed =
    props.page.board === null
        ? null
        : useBoardFeed(props.page.board, () => box.value);
const board = computed(() => feed?.board.value ?? null);

const plans = usePendingPlans();
const modalOpen = ref(false);
const modalTab = ref<BoardTab>('plan');
const pausesOpen = ref(false);
const lensOpen = ref(false);
const openBlockId = ref<string | null>(null);
const focusMatchId = ref<string | null>(null);

const openRow = computed<Row | null>(
    () =>
        board.value?.rows.find((row) =>
            row.blocks.some((block) => block.stageId === openBlockId.value),
        ) ?? null,
);
const openBlock = computed<Block | null>(
    () =>
        openRow.value?.blocks.find(
            (block) => block.stageId === openBlockId.value,
        ) ?? null,
);

function openModal(block: Block): void {
    openBlockId.value = block.stageId;
    focusMatchId.value = null;
    modalOpen.value = true;
}

/** The participant lens (board design §7.2): a match opens the block modal on its Tree tab, in focus. */
function openLensMatch(stageId: string, matchId: string): void {
    openBlockId.value = stageId;
    modalTab.value = 'tree';
    focusMatchId.value = matchId;
    modalOpen.value = true;
    lensOpen.value = false;
}

onMounted(() => {
    wide.value = window.matchMedia('(min-width: 1024px)').matches;
    const { zoom: fromHash, at } = parseHash(window.location.hash);
    zoom.value = fromHash;

    if (at !== null) {
        requestAnimationFrame(() => timeline.value?.scrollTo(at));
    }

    const query = new URLSearchParams(window.location.search);
    const fromUrl = query.get('block');

    if (fromUrl !== null) {
        openBlockId.value = fromUrl;
        modalTab.value = (
            ['plan', 'tree', 'people', 'call'].includes(query.get('tab') ?? '')
                ? query.get('tab')
                : 'plan'
        ) as BoardTab;
        modalOpen.value = true;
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

function setBox(minutes: string): void {
    box.value = Number(minutes);
    void feed?.refetch();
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

        <InputError :message="deskError" role="alert" />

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

            <select
                v-if="board"
                class="rounded-md border border-border bg-surface px-2 py-1"
                :aria-label="$t('Box')"
                :value="box"
                @change="setBox(($event.target as HTMLSelectElement).value)"
            >
                <option value="15">{{ 15 }}</option>
                <option value="30">{{ 30 }}</option>
                <option value="60">{{ 60 }}</option>
            </select>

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

            <button
                v-if="board"
                type="button"
                class="rounded-md border border-border px-3 py-1"
                :aria-expanded="lensOpen"
                @click="lensOpen = true"
            >
                {{ $t('People') }}
            </button>
        </div>

        <template v-if="board">
            <BoardTimeline
                v-if="wide"
                ref="timeline"
                :board="board"
                :zoom="zoom"
                :can-drag="props.page.powers.manageSchedule"
                @scrolled="remember"
                @open="openModal"
                @move="plans.move"
                @resize="plans.resize"
                @pauses="pausesOpen = true"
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

            <div
                v-if="Object.keys(plans.pending.value).length > 0"
                class="flex flex-wrap items-center gap-3 rounded-md border border-warning bg-surface-raised p-3 text-sm"
                role="status"
            >
                <span class="text-warning">{{ $t('Unsaved changes') }}</span>
                <span
                    v-for="(change, stageId) in plans.pending.value"
                    :key="stageId"
                >
                    {{ change.name }}:
                    <!-- datetime-raw: change.startsAt — a pending drag's instant, printed on the event's wall clock -->
                    {{
                        formatDateTime(
                            new Date(change.startsAt).toISOString(),
                            { timeZone: board.timezone ?? undefined },
                        )
                    }}
                    –
                    <!-- datetime-raw: change.endsAt — a pending drag's instant, printed on the event's wall clock -->
                    {{
                        formatDateTime(new Date(change.endsAt).toISOString(), {
                            timeZone: board.timezone ?? undefined,
                        })
                    }}
                </span>
                <Button size="sm" @click="plans.save">{{ $t('Save') }}</Button>
                <Button size="sm" variant="outline" @click="plans.discard">{{
                    $t('Discard')
                }}</Button>
            </div>

            <BlockModal
                v-model:open="modalOpen"
                v-model:tab="modalTab"
                :block="openBlock"
                :row="openRow"
                :zone="board.timezone"
                :powers="props.page.powers"
                :focus-match-id="focusMatchId"
            />
            <PauseEditor
                v-model:open="pausesOpen"
                :pauses="board.pauses"
                :event-id="board.eventId"
                :can-manage="props.page.powers.manageSchedule"
            />
            <LensDrawer
                v-model:open="lensOpen"
                :lens="board.lens"
                @match="openLensMatch"
            />
        </template>
    </div>
</template>

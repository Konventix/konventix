<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref } from 'vue';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import CompetitionFormatSections from '../../components/public/CompetitionFormatSections.vue';
import CompetitionHeader from '../../components/public/CompetitionHeader.vue';
import CompetitionStageSwitcher from '../../components/public/CompetitionStageSwitcher.vue';
import CompetitionTexts from '../../components/public/CompetitionTexts.vue';
import EntryPanel from '../../components/public/EntryPanel.vue';
import FieldList from '../../components/public/FieldList.vue';
import PrizeShowcase from '../../components/public/PrizeShowcase.vue';
import { usePollWhile } from '../../components/public/usePollWhile';

/**
 * A competition's public page (design §10): description and rules, the
 * calls to action, the bracket — canvas and table from one `BracketData` —
 * or the leaderboard, the standings, the schedule, the teams with their
 * rosters and the interested list. Polled every 30 s while it runs.
 *
 * Description and rules are the organizer's markdown rendered on the server
 * with raw HTML stripped and unsafe link targets dropped
 * (`TournamentPages::markdown()`), which is what makes `v-html` safe here.
 */
type Tab = 'overview' | 'chat';

const props = defineProps<{
    page: Konventix.Competition.Data.CompetitionPageData;
    /** Community's room panel, only for readers of the competition room (spec A6). */
    chat: Konventix.Competition.Data.CompetitionSlotData[];
}>();

usePollWhile(() => props.page.pollSeconds);

// A score is submitted to the running stage; an earlier or later one is read only.
const shownIsCurrent = computed(
    () =>
        props.page.stages.find((stage) => stage.current)?.id ===
            props.page.stageId || props.page.stages.length <= 1,
);

// The Chat tab exists only for readers of the room (spec A6). A link to
// `#chat` opens it directly; read in onMounted, never during SSR.
const active = ref<Tab>('overview');

// The panel mounts on the first visit to the tab, so the wall is visible
// when it opens (it scrolls to the newest line) and a reader who never opens
// the tab neither fetches nor subscribes. A reader who lost access (the
// next poll brings an empty `chat`) is shown the overview again.
const chatOpened = ref(false);
const shown = computed<Tab>(() =>
    props.chat.length > 0 ? active.value : 'overview',
);

onMounted(async () => {
    if (props.chat.length > 0 && window.location.hash === '#chat') {
        await select('chat');
        await nextTick();
        document.getElementById('chat')?.scrollIntoView?.();
    }
});

async function select(tab: Tab, focus = false): Promise<void> {
    active.value = tab;

    if (tab === 'chat') {
        chatOpened.value = true;
    }

    if (focus) {
        await nextTick();
        document.getElementById(`competition-tab-${tab}`)?.focus();
    }
}
</script>

<template>
    <Head
        :title="`${props.page.competition.name} – ${props.page.event.name}`"
    />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-8 px-4 py-6">
        <CompetitionHeader :page="props.page" />

        <CompetitionStageSwitcher
            v-if="props.page.stages.length > 1"
            :page="props.page"
        />

        <div
            v-if="props.chat.length > 0"
            role="tablist"
            :aria-label="$t('Tournament sections')"
            class="flex gap-1 border-b border-border"
        >
            <button
                v-for="tab in ['overview', 'chat'] as const"
                :id="`competition-tab-${tab}`"
                :key="tab"
                type="button"
                role="tab"
                :aria-selected="shown === tab"
                :aria-controls="`competition-panel-${tab}`"
                :tabindex="shown === tab ? 0 : -1"
                class="-mb-px border-b-2 px-3 py-2 text-sm font-medium focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                :class="
                    shown === tab
                        ? 'border-accent text-text'
                        : 'border-transparent text-text-muted hover:text-text'
                "
                @click="select(tab)"
                @keydown.right.prevent="
                    select(tab === 'overview' ? 'chat' : 'overview', true)
                "
                @keydown.left.prevent="
                    select(tab === 'overview' ? 'chat' : 'overview', true)
                "
            >
                {{ tab === 'overview' ? $t('Overview') : $t('Chat') }}
            </button>
        </div>

        <div
            id="competition-panel-overview"
            v-show="shown === 'overview'"
            :role="props.chat.length > 0 ? 'tabpanel' : undefined"
            :aria-labelledby="
                props.chat.length > 0 ? 'competition-tab-overview' : undefined
            "
            class="flex flex-col gap-8"
        >
            <CompetitionTexts :competition="props.page.competition" />

            <PrizeShowcase
                :prizes="props.page.prizes"
                :sponsors="props.page.sponsors"
            />

            <EntryPanel
                v-if="
                    props.page.competition.status === 'published' ||
                    props.page.viewer.enteredTeamName
                "
                :event="props.page.event"
                :competition="props.page.competition"
                :viewer="props.page.viewer"
            />

            <CompetitionFormatSections
                :page="props.page"
                :shown-is-current="shownIsCurrent"
            />

            <FieldList
                :event-slug="props.page.event.slug"
                :competition-slug="props.page.competition.slug"
                :teams="props.page.teams"
                :interested="props.page.interested"
            />
        </div>

        <div
            v-if="props.chat.length > 0"
            id="competition-panel-chat"
            v-show="shown === 'chat'"
            role="tabpanel"
            aria-labelledby="competition-tab-chat"
        >
            <template v-if="chatOpened">
                <template v-for="slot in props.chat" :key="slot.component">
                    <component
                        :is="resolveRegisteredComponent(slot.component)"
                        v-if="resolveRegisteredComponent(slot.component)"
                        v-bind="slot.props"
                        :show-heading="false"
                    />
                </template>
            </template>
        </div>
    </div>
</template>

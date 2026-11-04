<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { page as competitionPage } from '@/routes/competition';
import { tournaments } from '@/routes/competition/event';
import BracketView from '../../components/bracket/BracketView.vue';
import GrandPrixRaces from '../../components/grandprix/GrandPrixRaces.vue';
import GrandPrixStandings from '../../components/grandprix/GrandPrixStandings.vue';
import EntryPanel from '../../components/public/EntryPanel.vue';
import { formatEventDateTime } from '../../components/public/eventTime';
import FieldList from '../../components/public/FieldList.vue';
import {
    formatLabel,
    statusLabel,
    teamSizeLabel,
} from '../../components/public/labels';
import PrizeShowcase from '../../components/public/PrizeShowcase.vue';
import ScheduleList from '../../components/public/ScheduleList.vue';
import ScoreEntryForm from '../../components/public/ScoreEntryForm.vue';
import Standings from '../../components/public/Standings.vue';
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
type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};

type Tab = 'overview' | 'chat';

const props = defineProps<{
    page: Konventix.Competition.Data.CompetitionPageData;
    /** Community's room panel, only for readers of the competition room (spec A6). */
    chat: SlotContribution[];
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
        <div class="flex flex-col gap-2">
            <Link
                :href="tournaments(props.page.event.slug).url"
                class="text-sm text-text-muted underline-offset-4 hover:underline"
            >
                {{
                    $t('All tournaments – :event', {
                        event: props.page.event.name,
                    })
                }}
            </Link>
            <Heading
                as="h1"
                :title="props.page.competition.name"
                :description="`${props.page.competition.disciplineName} · ${teamSizeLabel(props.page.competition.teamSize)} · ${formatLabel(props.page.competition.format)}`"
            />
            <p class="text-sm text-text">
                <span
                    :class="
                        props.page.competition.status === 'cancelled'
                            ? 'text-danger'
                            : 'text-text'
                    "
                    >{{ statusLabel(props.page.competition.status) }}</span
                >
                ·
                <template v-if="props.page.competition.maxEntrants !== null">{{
                    $t(':count / :max teams', {
                        count: String(props.page.competition.entrants),
                        max: String(props.page.competition.maxEntrants),
                    })
                }}</template>
                <template v-else>{{
                    $tChoice(
                        '{1} :count team|[0,*] :count teams',
                        props.page.competition.entrants,
                    )
                }}</template>
                <template v-if="props.page.competition.startsAt">
                    ·
                    {{
                        $t('Start :time', {
                            time: formatEventDateTime(
                                props.page.competition.startsAt,
                                props.page.event.timezone,
                            ),
                        })
                    }}
                </template>
            </p>
        </div>

        <nav
            v-if="props.page.stages.length > 1"
            :aria-label="$t('Stages')"
            class="flex flex-wrap gap-1 border-b border-border"
            data-testid="stage-switcher"
        >
            <Link
                v-for="stage in props.page.stages"
                :key="stage.id"
                :href="
                    competitionPage(
                        {
                            slug: props.page.event.slug,
                            competition: props.page.competition.slug,
                        },
                        { query: { stage: stage.id } },
                    ).url
                "
                preserve-scroll
                :aria-current="
                    stage.id === props.page.stageId ? 'page' : undefined
                "
                class="-mb-px border-b-2 px-3 py-2 text-sm font-medium focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                :class="
                    stage.id === props.page.stageId
                        ? 'border-accent text-text'
                        : 'border-transparent text-text-muted hover:text-text'
                "
            >
                {{ stage.name }}
                <span v-if="stage.current" class="text-xs text-text-muted">
                    ({{ $t('running') }})
                </span>
                <span v-else-if="!stage.started" class="text-xs text-text-muted">
                    ({{ $t('not started') }})
                </span>
            </Link>
        </nav>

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
            <!-- eslint-disable-next-line vue/no-v-html -->
            <div
                v-if="props.page.competition.descriptionHtml"
                class="flex flex-col gap-3 text-text [&_a]:underline [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:pl-5"
                :lang="
                    $page.props.contentLocale !== $page.props.locale
                        ? $page.props.contentLocale
                        : undefined
                "
                v-html="props.page.competition.descriptionHtml"
            />

            <details
                v-if="props.page.competition.rulesHtml"
                class="rounded-surfaces edge-surfaces border-border p-4 shadow-surfaces-flat"
            >
                <summary class="cursor-pointer font-medium text-text">
                    {{ $t('Rules') }}
                </summary>
                <!-- eslint-disable-next-line vue/no-v-html -->
                <div
                    class="mt-3 flex flex-col gap-3 text-text [&_a]:underline [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:pl-5"
                    :lang="
                        $page.props.contentLocale !== $page.props.locale
                            ? $page.props.contentLocale
                            : undefined
                    "
                    v-html="props.page.competition.rulesHtml"
                />
            </details>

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

            <template v-if="props.page.competition.format === 'leaderboard'">
                <ScoreEntryForm
                    v-if="
                        props.page.viewer.canSubmitScore &&
                        shownIsCurrent
                    "
                    :competition="props.page.competition"
                    :entrant-id="props.page.viewer.entrantId"
                />

                <section
                    class="flex flex-col gap-3"
                    aria-labelledby="board-heading"
                >
                    <h2
                        id="board-heading"
                        class="text-lg font-medium text-text"
                    >
                        {{ $t('Leaderboard') }}
                    </h2>
                    <Standings
                        :standings="props.page.standings"
                        :unit="props.page.competition.unit"
                        :decimals="props.page.competition.decimals"
                    />
                </section>
            </template>

            <template
                v-else-if="
                    props.page.competition.format === 'grand_prix' &&
                    props.page.competition.grandPrix
                "
            >
                <section
                    class="flex flex-col gap-3"
                    aria-labelledby="races-heading"
                >
                    <h2
                        id="races-heading"
                        class="text-lg font-medium text-text"
                    >
                        {{ $t('Races') }}
                    </h2>
                    <GrandPrixRaces
                        v-if="props.page.bracket"
                        :matches="props.page.bracket.matches"
                        :grand-prix="props.page.competition.grandPrix"
                        :event-slug="props.page.event.slug"
                        :competition-slug="props.page.competition.slug"
                    />
                    <p v-else class="text-sm text-text-muted">
                        {{ $t('The lobbies are drawn after signup closes.') }}
                    </p>
                </section>

                <GrandPrixStandings
                    :standings="props.page.standings"
                    :grand-prix="props.page.competition.grandPrix"
                />
            </template>

            <template v-else>
                <section
                    class="flex flex-col gap-3"
                    aria-labelledby="bracket-heading"
                >
                    <h2
                        id="bracket-heading"
                        class="text-lg font-medium text-text"
                    >
                        {{ $t('Bracket') }}
                    </h2>
                    <BracketView
                        v-if="props.page.bracket"
                        :bracket="props.page.bracket"
                        :event-slug="props.page.event.slug"
                        :competition-slug="props.page.competition.slug"
                        :event-timezone="props.page.event.timezone"
                    />
                    <p v-else class="text-sm text-text-muted">
                        {{ $t('The bracket is drawn after signup closes.') }}
                    </p>
                </section>

                <ScheduleList
                    v-if="props.page.bracket"
                    :event-slug="props.page.event.slug"
                    :competition-slug="props.page.competition.slug"
                    :matches="props.page.bracket.matches"
                    :event-timezone="props.page.event.timezone"
                />

                <section
                    class="flex flex-col gap-3"
                    aria-labelledby="standings-heading"
                >
                    <h2
                        id="standings-heading"
                        class="text-lg font-medium text-text"
                    >
                        {{ $t('Standings') }}
                    </h2>
                    <Standings :standings="props.page.standings" :unit="null" />
                </section>
            </template>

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

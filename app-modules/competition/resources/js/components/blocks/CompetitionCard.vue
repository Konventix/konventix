<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { formatEventDateTime } from '../public/eventTime';
import { formatLabel, teamSizeLabel } from '../public/labels';
import {
    signupCallToAction,
    signupIsRunning,
    signupStateLabel,
    signupStateTone,
} from './signupState';

/**
 * One competition as the page-builder blocks show it (D-CMP-46): the key
 * facts of the tournament overview, the state of its signup with its close,
 * how full it is, and the button to its page. The list block repeats it, the
 * widget shows it once.
 *
 * Dates are printed on the event's clock (ADR-0027) through
 * `formatEventDateTime`. The button is a plain link: signing in and entering
 * happen on the competition's page, so the card is the same for everybody.
 * The link text says what it does and, for a screen reader reading a list of
 * links, which tournament it is for.
 */
type Card = Konventix.Competition.Data.Blocks.CompetitionCardData;

const props = withDefaults(
    defineProps<{
        competition: Card;
        timezone: string | null;
        /** Print the name; the widget skips it when its heading already is the name. */
        showName?: boolean;
        nameTag?: 'h2' | 'h3';
    }>(),
    { showName: true, nameTag: 'h3' },
);

const running = computed(() => signupIsRunning(props.competition.state));
</script>

<template>
    <article
        class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
    >
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <component
                :is="props.nameTag"
                v-if="props.showName"
                class="text-lg font-medium text-text"
            >
                {{ props.competition.name }}
            </component>
            <span
                class="text-sm font-medium"
                :class="signupStateTone(props.competition.state)"
            >
                {{ signupStateLabel(props.competition.state) }}
            </span>
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm sm:grid-cols-4">
            <div>
                <dt class="text-text-muted">{{ $t('Discipline') }}</dt>
                <dd class="text-text">
                    {{ props.competition.disciplineName }} ·
                    {{ teamSizeLabel(props.competition.teamSize) }}
                </dd>
            </div>
            <div>
                <dt class="text-text-muted">{{ $t('Format') }}</dt>
                <dd class="text-text">
                    {{ formatLabel(props.competition.format) }}
                </dd>
            </div>
            <div>
                <dt class="text-text-muted">{{ $t('Teams') }}</dt>
                <dd class="text-text">
                    <template v-if="props.competition.maxEntrants !== null">{{
                        $t(':count / :max teams', {
                            count: String(props.competition.entrants),
                            max: String(props.competition.maxEntrants),
                        })
                    }}</template>
                    <template v-else>{{
                        $tChoice(
                            '{1} :count team|[0,*] :count teams',
                            props.competition.entrants,
                        )
                    }}</template>
                </dd>
            </div>
            <div v-if="props.competition.startsAt">
                <dt class="text-text-muted">{{ $t('Starts') }}</dt>
                <dd class="text-text">
                    {{
                        formatEventDateTime(
                            props.competition.startsAt,
                            props.timezone,
                        )
                    }}
                </dd>
            </div>
            <div
                v-if="
                    props.competition.state === 'upcoming' &&
                    props.competition.signupOpensAt
                "
            >
                <dt class="text-text-muted">{{ $t('Signup opens') }}</dt>
                <dd class="text-text">
                    {{
                        formatEventDateTime(
                            props.competition.signupOpensAt,
                            props.timezone,
                        )
                    }}
                </dd>
            </div>
            <div v-if="running && props.competition.signupClosesAt">
                <dt class="text-text-muted">{{ $t('Signup closes') }}</dt>
                <dd class="text-text">
                    {{
                        formatEventDateTime(
                            props.competition.signupClosesAt,
                            props.timezone,
                        )
                    }}
                </dd>
            </div>
        </dl>

        <div>
            <Link
                :href="props.competition.url"
                class="inline-flex items-center rounded-controls edge-controls-flat px-4 py-2 text-sm font-medium shadow-controls-flat"
                :class="
                    props.competition.state === 'open'
                        ? 'bg-accent text-on-accent hover:bg-accent/90'
                        : 'border-border bg-surface text-text hover:bg-subtle'
                "
            >
                {{ signupCallToAction(props.competition.state) }}
                <span class="sr-only"> – {{ props.competition.name }}</span>
            </Link>
        </div>
    </article>
</template>

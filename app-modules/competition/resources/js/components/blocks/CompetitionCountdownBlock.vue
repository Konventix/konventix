<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import CountdownTimer from '@/components/countdown/CountdownTimer.vue';
import { formatEventDateTime } from '../public/eventTime';
import { signupIsRunning, signupStateLabel } from './signupState';

/**
 * The "Signup countdown" page block (D-CMP-46): counts down to the
 * competition's signup close and says "closed" afterwards. The server decides
 * the state (`SignupState`), so a signup that is closed, running, finished or
 * called off renders as a sentence and never as a timer; the shared
 * `CountdownTimer` handles a page that was open when the clock ran out and
 * swaps to the same sentence through its `finished` slot — Event's own
 * countdown, which has no after-state, is untouched.
 *
 * A competition without a close has nothing to count down to; the block says
 * the signup is open. A signup that is not open yet says when it will be.
 */
const props = defineProps<{
    found: boolean;
    label: string | null;
    eventName: string | null;
    timezone: string | null;
    competition: Konventix.Competition.Data.Blocks.CompetitionCardData | null;
}>();

const target = computed(() => {
    const competition = props.competition;

    return competition !== null &&
        signupIsRunning(competition.state) &&
        competition.signupClosesAt !== null
        ? competition.signupClosesAt
        : null;
});
</script>

<template>
    <section
        v-if="props.found && props.competition"
        class="flex flex-col items-center gap-4 text-center"
    >
        <p class="text-sm font-medium tracking-wide text-text-muted uppercase">
            <template v-if="target"
                >{{ props.label ?? $t('Signup closes in') }} —
            </template>
            <Link
                :href="props.competition.url"
                class="underline-offset-4 hover:underline"
            >
                {{ props.competition.name }}
            </Link>
        </p>

        <template v-if="target">
            <CountdownTimer :target-iso="target">
                <template #finished>
                    <p class="text-xl font-semibold text-text">
                        {{ $t('Signup closed') }}
                    </p>
                </template>
            </CountdownTimer>
            <p class="text-sm text-text-muted">
                {{ $t('Signup closes') }}
                {{ formatEventDateTime(target, props.timezone) }}
            </p>
            <p
                v-if="props.competition.state === 'full'"
                class="text-sm font-medium text-warning"
            >
                {{ signupStateLabel('full') }}
            </p>
        </template>

        <p
            v-else-if="
                props.competition.state === 'upcoming' &&
                props.competition.signupOpensAt
            "
            class="text-lg font-medium text-text"
        >
            {{ $t('Signup opens') }}
            {{
                formatEventDateTime(
                    props.competition.signupOpensAt,
                    props.timezone,
                )
            }}
        </p>

        <p v-else class="text-xl font-semibold text-text">
            {{ signupStateLabel(props.competition.state) }}
        </p>
    </section>
</template>

<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { nextTick, onMounted, ref, watch } from 'vue';
import { start as startMatch } from '@/routes/admin/competition-matches';
import MatchBoard from '../desk/MatchBoard.vue';
import ResultDialog from '../desk/ResultDialog.vue';
import type { ResultMode } from '../desk/ResultDialog.vue';
import ScheduleMatchDialog from '../desk/ScheduleMatchDialog.vue';
import VerificationQueue from '../desk/VerificationQueue.vue';

/**
 * The Tree tab (board design §7.4, ruling 6): the desk's own match board and
 * dialogs for this stage — start, schedule, record, correct, resolve — with
 * exactly the desk's capabilities; a leaderboard shows the verification
 * queue instead. The board never gets a second implementation of a match
 * action. `focusMatchId` (the participant lens, §7.2) scrolls the named
 * match into view once the board has rendered.
 */
type Match = Konventix.Competition.Data.DeskMatchData;

const props = defineProps<{
    data: Konventix.Competition.Data.BoardStageData;
    focusMatchId?: string | null;
}>();

function focusMatch(): void {
    if (!props.focusMatchId) {
        return;
    }

    void nextTick(() => {
        document
            .querySelector(`[data-match-id="${props.focusMatchId}"]`)
            ?.scrollIntoView({ block: 'center' });
    });
}

onMounted(focusMatch);
watch(() => props.focusMatchId, focusMatch);

const resultOpen = ref(false);
const resultMode = ref<ResultMode>('record');
const scheduleOpen = ref(false);
const selected = ref<Match | null>(null);

function openResult(match: Match, mode: ResultMode): void {
    selected.value = match;
    resultMode.value = mode;
    resultOpen.value = true;
}

function openSchedule(match: Match): void {
    selected.value = match;
    scheduleOpen.value = true;
}

function start(match: Match): void {
    router.post(startMatch(match.id).url, {}, { preserveScroll: true });
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <VerificationQueue
            v-if="
                props.data.desk.stage?.isLeaderboard &&
                props.data.desk.powers.recordResults
            "
            :stage="props.data.desk.stage"
            :queue="props.data.desk.queue"
            :field="props.data.desk.field"
        />
        <MatchBoard
            v-else-if="
                props.data.desk.stage && props.data.desk.matches.length > 0
            "
            :stage-id="props.data.desk.stage.id"
            :matches="props.data.desk.matches"
            :starts-at="props.data.desk.startsAt"
            :powers="props.data.desk.powers"
            @result="openResult"
            @schedule="openSchedule"
            @start="start"
        />
        <p v-else class="text-sm text-text-muted">
            {{ $t('This stage is not drawn yet.') }}
        </p>

        <ResultDialog
            v-model:open="resultOpen"
            :match="selected"
            :mode="resultMode"
        />
        <ScheduleMatchDialog
            v-model:open="scheduleOpen"
            :match="selected"
            :starts-at="props.data.desk.startsAt"
        />
    </div>
</template>

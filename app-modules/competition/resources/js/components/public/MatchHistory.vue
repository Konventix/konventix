<script setup lang="ts">
import { formatDateTime } from '@/lib/datetime';
import { historyLabel } from './labels';

/**
 * A match's history as its sides read it (design §8.6): what happened, when,
 * for which team, the score line and the note — a dispute's reason, the
 * desk's resolution, a correction's explanation. Oldest first. A reported
 * proof opens in a new tab through the participant proof route (#322).
 */
const props = defineProps<{
    history: Konventix.Competition.Data.MatchHistoryRowData[];
}>();

function scoreLine(scores: Record<number, number | null> | null): string {
    if (scores === null) {
        return '';
    }

    return Object.values(scores)
        .map((score) => (score === null ? '–' : String(score)))
        .join(' : ');
}
</script>

<template>
    <section class="flex flex-col gap-3" aria-labelledby="history-heading">
        <h2 id="history-heading" class="text-lg font-medium text-text">
            {{ $t('History') }}
        </h2>

        <p v-if="props.history.length === 0" class="text-sm text-text-muted">
            {{ $t('Nothing has happened yet.') }}
        </p>

        <ol v-else class="flex flex-col gap-2">
            <li
                v-for="(row, index) in props.history"
                :key="index"
                class="flex flex-col gap-0.5 rounded-surfaces-panel edge-surfaces border-border px-3 py-2 text-sm"
            >
                <span class="text-text">
                    {{ historyLabel(row.kind) }}
                    <template v-if="row.teamName">
                        · {{ row.teamName }}</template
                    >
                    <template v-if="row.scores">
                        · {{ scoreLine(row.scores) }}</template
                    >
                </span>
                <span v-if="row.at" class="text-xs text-text-muted">{{
                    formatDateTime(row.at)
                }}</span>
                <span v-if="row.note" class="text-text-muted">{{
                    row.note
                }}</span>
                <a
                    v-if="row.proofUrl"
                    :href="row.proofUrl"
                    target="_blank"
                    rel="noopener"
                    class="w-fit text-sm underline underline-offset-4 hover:text-accent"
                    >{{ $t('View proof') }}</a
                >
            </li>
        </ol>
    </section>
</template>

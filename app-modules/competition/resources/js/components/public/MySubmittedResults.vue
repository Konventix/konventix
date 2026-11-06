<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';

/** The person's leaderboard scores with the desk's verdict. */
defineProps<{
    entries: Konventix.Competition.Data.MyScoreEntryData[];
}>();

function scoreStateLabel(state: string): string {
    const labels: Record<string, string> = {
        pending: trans('Waiting for the organizers'),
        verified: trans('Confirmed'),
        rejected: trans('Rejected'),
    };

    return labels[state] ?? state;
}
</script>

<template>
    <section class="flex flex-col gap-2" aria-labelledby="scores-heading">
        <h2 id="scores-heading" class="text-lg font-medium text-text">
            {{ $t('Submitted results') }}
        </h2>
        <ul class="flex flex-col gap-1">
            <li
                v-for="(entry, index) in entries"
                :key="index"
                class="text-sm text-text"
            >
                {{ entry.competitionName }} · {{ entry.teamName }}
                <template v-if="entry.heat !== null">
                    ·
                    {{
                        $t('Heat :heat', { heat: String(entry.heat) })
                    }}</template
                >
                · {{ entry.value }} ·
                <span
                    :class="
                        entry.state === 'verified'
                            ? 'text-success'
                            : entry.state === 'rejected'
                              ? 'text-danger'
                              : 'text-text-muted'
                    "
                    >{{ scoreStateLabel(entry.state) }}</span
                >
                <template v-if="entry.rejectionNote">
                    – {{ entry.rejectionNote }}</template
                >
            </li>
        </ul>
    </section>
</template>

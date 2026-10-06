<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import {
    confirm as confirmServerResult,
    reject as rejectServerResult,
} from '@/routes/admin/competition-matches/server-result';
import { matchLabel } from './matchLabel';

/**
 * Game-server results waiting for the desk (spec A8): `desk_confirm` at
 * once, `sides_confirm` once the teams' window ran out. Confirm records the
 * server's score through the desk; reject leaves the match to normal
 * reporting. A disputed match is decided in the dispute list, so its result
 * offers no confirm. Shown on the competition desk and, per match, in the
 * chat inbox.
 */
type Match = Konventix.Competition.Data.DeskMatchData;

const props = defineProps<{
    results: Konventix.Competition.Data.DeskServerResultData[];
    matches: Match[];
    canRecord: boolean;
    heading?: boolean;
}>();

const matchesById = computed(
    () => new Map(props.matches.map((match) => [match.id, match])),
);

function score(
    result: Konventix.Competition.Data.DeskServerResultData,
): string {
    const match = matchesById.value.get(result.matchId);

    return Object.entries(result.scores)
        .map(([position, value]) => {
            const name =
                match?.sides.find((side) => side.position === Number(position))
                    ?.teamName ?? trans('Side :position', { position });

            return `${name} ${value ?? '–'}`;
        })
        .join(' : ');
}

function confirmResult(matchId: string): void {
    router.post(confirmServerResult(matchId).url, {}, { preserveScroll: true });
}

function rejectResult(matchId: string): void {
    router.post(rejectServerResult(matchId).url, {}, { preserveScroll: true });
}
</script>

<template>
    <section class="flex flex-col gap-3" aria-labelledby="desk-server-results">
        <h2
            v-if="props.heading !== false"
            id="desk-server-results"
            class="text-lg font-medium text-text"
        >
            {{ $t('Game server results for the desk') }}
            <span class="text-text-muted">({{ props.results.length }})</span>
        </h2>

        <p v-if="props.results.length === 0" class="text-sm text-text-muted">
            {{ $t('No game server result is waiting for the desk.') }}
        </p>

        <ul v-else class="flex flex-col gap-2">
            <li
                v-for="result in props.results"
                :key="result.matchId"
                class="flex flex-wrap items-center gap-3 rounded-md border border-border bg-surface p-3 text-sm"
            >
                <span class="font-medium text-text">{{
                    matchLabel(result)
                }}</span>
                <span class="text-text">{{
                    $t('Game server result :score', { score: score(result) })
                }}</span>
                <span class="text-text-muted">{{
                    $t('With the desk since :time', {
                        time: formatDateTime(result.escalatedAt),
                    })
                }}</span>
                <span
                    v-if="matchesById.get(result.matchId)?.disputed"
                    class="text-text-muted"
                    >{{ $t('The dispute decides this match.') }}</span
                >
                <span v-if="props.canRecord" class="ml-auto flex gap-2">
                    <Button
                        v-if="!matchesById.get(result.matchId)?.disputed"
                        size="sm"
                        @click="confirmResult(result.matchId)"
                        >{{ $t('Confirm') }}</Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        @click="rejectResult(result.matchId)"
                        >{{ $t('Reject') }}</Button
                    >
                </span>
            </li>
        </ul>
    </section>
</template>

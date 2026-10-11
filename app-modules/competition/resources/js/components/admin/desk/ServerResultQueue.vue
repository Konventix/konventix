<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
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
 * reporting, after a confirmation (it cannot be undone). Both post the
 * report id the row shows, so a stale row is refused rather than applied to
 * a newer result. A row's buttons are off while its request is in flight. A
 * disputed match is decided in the dispute list, so its result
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
        .sort(([first], [second]) => Number(first) - Number(second))
        .map(([position, value], index) => {
            const name =
                result.sides[index] ??
                match?.sides.find((side) => side.position === Number(position))
                    ?.teamName ??
                trans('Side :position', { position });

            return `${name} ${value ?? '–'}`;
        })
        .join(' : ');
}

const ask = useConfirm();
const busy = ref<Set<string>>(new Set());

function teams(
    result: Konventix.Competition.Data.DeskServerResultData,
): string {
    if (result.sides.length > 0) {
        return result.sides.join(' – ');
    }

    const match = matchesById.value.get(result.matchId);
    const names = (match?.sides ?? []).map(
        (side) =>
            side.teamName ??
            trans('Side :position', { position: String(side.position) }),
    );

    return names.length > 0 ? names.join(' – ') : matchLabel(result);
}

function isDisputed(
    result: Konventix.Competition.Data.DeskServerResultData,
): boolean {
    return (
        result.disputed ||
        matchesById.value.get(result.matchId)?.disputed === true
    );
}

function post(
    url: string,
    result: Konventix.Competition.Data.DeskServerResultData,
): void {
    router.post(
        url,
        { reportId: result.reportId },
        {
            preserveScroll: true,
            onStart: () => {
                busy.value = new Set(busy.value).add(result.matchId);
            },
            onFinish: () => {
                const next = new Set(busy.value);
                next.delete(result.matchId);
                busy.value = next;
            },
        },
    );
}

function confirmResult(
    result: Konventix.Competition.Data.DeskServerResultData,
): void {
    post(confirmServerResult(result.matchId).url, result);
}

async function rejectResult(
    result: Konventix.Competition.Data.DeskServerResultData,
    event: Event,
): Promise<void> {
    const confirmed = await ask(
        {
            title: trans('Reject this game server result?'),
            body: trans(
                'The match goes back to normal reporting. The same result will not be filed again.',
            ),
            confirmLabel: trans('Reject'),
            destructive: true,
        },
        event.currentTarget as HTMLElement | null,
    );

    if (confirmed) {
        post(rejectServerResult(result.matchId).url, result);
    }
}
</script>

<template>
    <section
        class="flex flex-col gap-3"
        :aria-labelledby="
            props.heading !== false ? 'desk-server-results' : undefined
        "
        :aria-label="
            props.heading === false
                ? $t('Game server results for the desk')
                : undefined
        "
    >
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
                    result.stageName === null
                        ? matchLabel(result)
                        : `${result.stageName} · ${matchLabel(result)}`
                }}</span>
                <span class="min-w-0 break-words text-text">{{
                    $t('Game server result :score', { score: score(result) })
                }}</span>
                <span
                    v-if="result.winnerName !== null"
                    class="min-w-0 break-words text-text"
                    >{{
                        $t('Winner named by the server: :name', {
                            name: result.winnerName,
                        })
                    }}</span
                >
                <span class="text-text-muted">{{
                    $t('With the desk since :time', {
                        time: formatDateTime(result.escalatedAt),
                    })
                }}</span>
                <span v-if="isDisputed(result)" class="text-text-muted">{{
                    $t('The dispute decides this match.')
                }}</span>
                <span
                    v-if="props.canRecord"
                    class="ml-auto flex flex-wrap gap-2"
                >
                    <Button
                        v-if="!isDisputed(result)"
                        size="sm"
                        :disabled="busy.has(result.matchId)"
                        :aria-label="
                            $t('Confirm result for :teams', {
                                teams: teams(result),
                            })
                        "
                        @click="confirmResult(result)"
                        >{{ $t('Confirm') }}</Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="busy.has(result.matchId)"
                        :aria-label="
                            $t('Reject result for :teams', {
                                teams: teams(result),
                            })
                        "
                        @click="rejectResult(result, $event)"
                        >{{ $t('Reject') }}</Button
                    >
                </span>
            </li>
        </ul>
    </section>
</template>

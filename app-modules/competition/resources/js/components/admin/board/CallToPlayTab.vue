<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import { callToPlay } from '@/routes/admin/competition-stages';
import { roundLabel } from '../desk/matchLabel';
import { canCallBlock, canCallRound } from './callToPlay';

/**
 * Call to play (board design §7.4): one button per open round and one for
 * the block. Each shows its last call and stays disabled for 15 minutes
 * after it — the server refuses inside the window anyway.
 */
const props = defineProps<{
    block: Konventix.Competition.Data.BoardBlockData;
    calls: Konventix.Competition.Data.BoardPlayCallData[];
    canManage: boolean;
}>();

const WINDOW_MS = 15 * 60_000;

function lastCall(roundKey: string | null): string | null {
    return (
        props.calls.find((call) => call.roundKey === roundKey)?.issuedAt ?? null
    );
}

function blocked(roundKey: string | null): boolean {
    const last = lastCall(roundKey);

    return last !== null && Date.now() - Date.parse(last) < WINDOW_MS;
}

function call(roundKey: string | null): void {
    router.post(
        callToPlay(props.block.stageId).url,
        { roundKey },
        { preserveScroll: true },
    );
}
</script>

<template>
    <ul class="flex flex-col gap-2 text-sm">
        <li
            v-for="round in props.block.rounds.filter(
                (each) => each.openMatches > 0,
            )"
            :key="round.key"
            class="flex items-center justify-between gap-3"
        >
            <span>
                {{ roundLabel(round.bracket, round.round) }} ·
                {{ $t(':count open', { count: String(round.openMatches) }) }}
                <template v-if="lastCall(round.key)">
                    ·
                    {{
                        $t('last call :time', {
                            time: formatDateTime(lastCall(round.key)),
                        })
                    }}</template
                >
            </span>
            <Button
                v-if="props.canManage && canCallRound(round)"
                size="sm"
                :disabled="blocked(round.key)"
                @click="call(round.key)"
                >{{ $t('Ask them to play') }}</Button
            >
        </li>
        <li
            class="flex items-center justify-between gap-3 border-t border-border pt-2"
        >
            <span>
                {{ $t('The whole block') }}
                <template v-if="lastCall(null)">
                    ·
                    {{
                        $t('last call :time', {
                            time: formatDateTime(lastCall(null)),
                        })
                    }}</template
                >
            </span>
            <Button
                v-if="props.canManage && canCallBlock(props.block.rounds)"
                size="sm"
                :disabled="blocked(null)"
                @click="call(null)"
                >{{ $t('Ask them to play') }}</Button
            >
        </li>
    </ul>
</template>

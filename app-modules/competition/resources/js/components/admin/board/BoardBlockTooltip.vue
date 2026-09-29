<script setup lang="ts">
import { computed } from 'vue';
import { formatDateTime } from '@/lib/datetime';
import { statusLabel } from './boardLabels';

/**
 * The hover tooltip for one block (board design §7.2): the planned and
 * projected windows, work done, dispersion, blocking share, calibration,
 * and either the leaderboard verification count or the round count with the
 * current round's play/turnaround/reserve whiskers. Split out of
 * `BoardBlock.vue` — purely presentational, no drag/tap state.
 */
type Block = Konventix.Competition.Data.BoardBlockData;

const props = defineProps<{
    block: Block;
    zone: string | null;
}>();

const whisker = computed(() => {
    const current =
        props.block.rounds.find((round) => round.current) ??
        props.block.rounds[0];

    return current === undefined
        ? null
        : {
              low: current.playMinutes,
              box: current.turnaround,
              high: current.turnaround + current.reserve,
          };
});
</script>

<template>
    <div
        role="tooltip"
        class="absolute top-full z-30 mt-1 w-64 rounded-md border border-border bg-surface p-2 text-xs text-text shadow"
    >
        <p class="font-medium">
            {{ props.block.name }} · {{ statusLabel(props.block.status) }}
        </p>
        <p>
            {{ $t('Planned') }}:
            {{
                formatDateTime(props.block.plannedStartsAt, {
                    timeZone: props.zone ?? undefined,
                })
            }}
            –
            {{
                formatDateTime(props.block.plannedEndsAt, {
                    timeZone: props.zone ?? undefined,
                })
            }}
        </p>
        <p>
            {{ $t('Projected') }}:
            {{
                formatDateTime(props.block.projectedStartsAt, {
                    timeZone: props.zone ?? undefined,
                })
            }}
            –
            {{
                formatDateTime(props.block.projectedEndsAt, {
                    timeZone: props.zone ?? undefined,
                })
            }}
        </p>
        <p>
            {{ $t('Work done') }}:
            {{ Math.round(props.block.workDone * 100) }} % ·
            {{ $t('Dispersion') }}:
            {{ Math.round(props.block.dispersion * 100) }} %
        </p>
        <p>
            {{ $t('Blocking share') }}:
            {{ Math.round(props.block.blockingShare * 100) }} % ·
            {{ $t('Calibration') }}:
            {{ props.block.calibration.toFixed(2) }}
        </p>
        <p v-if="props.block.isLeaderboard">
            {{ $t('Verified entries') }}:
            {{ props.block.leaderboardVerified }} /
            {{ props.block.leaderboardExpected }}
        </p>
        <p v-else>
            {{ $t('Rounds') }}: {{ props.block.rounds.length
            }}<template v-if="whisker">
                · {{ whisker.low }}–{{ whisker.box }}–{{ whisker.high }}
                {{ $t('min') }}</template
            >
        </p>
    </div>
</template>

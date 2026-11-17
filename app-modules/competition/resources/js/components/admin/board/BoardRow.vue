<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { formatEventDateTime } from '@/lib/datetime';
import { desk } from '@/routes/admin/competitions';
import { consoleStatusLabel } from '../../public/labels';
import type { AxisRange } from './boardAxis';
import { bandGeometry } from './boardAxis';
import BoardBlock from './BoardBlock.vue';
import { signupWindowLabel, slackChip, slackClass } from './boardLabels';

type Block = Konventix.Competition.Data.BoardBlockData;
type Row = Konventix.Competition.Data.BoardRowData;

const props = defineProps<{
    row: Row;
    range: AxisRange;
    width: number;
    canDrag: boolean;
    zone: string | null;
}>();

const emit = defineEmits<{
    open: [block: Block];
    move: [block: Block, deltaPx: number];
    resize: [block: Block, deltaPx: number];
}>();
</script>

<template>
    <div class="flex border-b border-border">
        <div
            class="sticky left-0 z-20 flex w-64 shrink-0 flex-col gap-1 border-r border-border bg-surface p-2 text-sm"
        >
            <Link
                :href="desk(props.row.competitionId).url"
                class="truncate font-medium text-text underline-offset-4 hover:underline"
            >
                {{ props.row.name }}
            </Link>
            <span class="text-xs text-text-muted"
                >{{ props.row.disciplineName }} ·
                {{ consoleStatusLabel(props.row.status) }}</span
            >
            <span class="flex items-center gap-2 text-xs">
                <span
                    v-if="props.row.slackMinutes !== null"
                    class="rounded px-1.5 py-0.5 font-mono"
                    :class="slackClass(props.row.slackState)"
                >
                    {{ slackChip(props.row.slackMinutes) }}
                </span>
            </span>
            <dl
                class="grid grid-cols-[auto_1fr] gap-x-2 text-xs text-text-muted"
                data-testid="board-row-times"
            >
                <dt>{{ $t('Signup') }}</dt>
                <dd data-testid="board-row-signup">
                    {{
                        signupWindowLabel(
                            props.row.signupOpensAt,
                            props.row.signupClosesAt,
                            (instant) =>
                                formatEventDateTime(instant, props.zone),
                        )
                    }}
                </dd>
                <dt>{{ $t('Starts') }}</dt>
                <dd data-testid="board-row-start">
                    {{
                        props.row.startsAt
                            ? formatEventDateTime(
                                  props.row.startsAt,
                                  props.zone,
                              )
                            : '—'
                    }}
                </dd>
                <dt>{{ $t('Must finish by') }}</dt>
                <dd data-testid="board-row-deadline">
                    {{
                        props.row.mustFinishBy
                            ? formatEventDateTime(
                                  props.row.mustFinishBy,
                                  props.zone,
                              )
                            : $t('End of the event')
                    }}
                </dd>
            </dl>
        </div>
        <div
            class="relative min-h-16 shrink-0"
            :style="{ width: `${props.width}px` }"
        >
            <template v-for="phase in props.row.phases" :key="phase.kind">
                <div
                    v-if="
                        bandGeometry(
                            phase.startsAt,
                            phase.endsAt,
                            props.range,
                            props.width,
                        )
                    "
                    class="absolute top-0 h-1.5 rounded-sm bg-accent/40"
                    :title="phase.kind"
                    :style="{
                        left: `${bandGeometry(phase.startsAt, phase.endsAt, props.range, props.width)!.left}px`,
                        width: `${bandGeometry(phase.startsAt, phase.endsAt, props.range, props.width)!.width}px`,
                    }"
                />
            </template>
            <BoardBlock
                v-for="block in props.row.blocks"
                :key="block.stageId"
                :block="block"
                :row="props.row"
                :range="props.range"
                :width="props.width"
                :can-drag="props.canDrag"
                :zone="props.zone"
                @open="emit('open', block)"
                @move="(delta) => emit('move', block, delta)"
                @resize="(delta) => emit('resize', block, delta)"
            />
        </div>
    </div>
</template>

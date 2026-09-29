<script setup lang="ts">
import { computed } from 'vue';
import type { AxisRange } from './boardAxis';
import { xFor } from './boardAxis';

/**
 * The demand curve (bars per box) and the collision strip (heat per box)
 * under the rows, on the same axis (board design §7.2). Heat steps on
 * tokens: none, warning from a collision factor of 0.1, danger from 0.3.
 */
const props = defineProps<{
    demand: Konventix.Competition.Data.BoardDemandBoxData[];
    range: AxisRange;
    width: number;
    boxMinutes: number;
}>();

const peak = computed(() =>
    Math.max(1, ...props.demand.map((box) => box.demand)),
);
const boxWidth = computed(() =>
    xFor(
        props.range.start + props.boxMinutes * 60_000,
        props.range,
        props.width,
    ),
);

function heat(factor: number): string {
    if (factor >= 0.3) {
        return 'bg-danger';
    }

    return factor >= 0.1 ? 'bg-warning' : 'bg-surface-muted';
}
</script>

<template>
    <div class="flex border-t border-border">
        <div
            class="sticky left-0 z-20 flex w-64 shrink-0 flex-col justify-around border-r border-border bg-surface p-2 text-xs text-text-muted"
        >
            <span>{{ $t('Demand') }}</span>
            <span>{{ $t('Collisions') }}</span>
        </div>
        <div
            class="relative h-20 shrink-0"
            :style="{ width: `${props.width}px` }"
        >
            <div
                v-for="box in props.demand"
                :key="box.startsAt"
                role="img"
                class="absolute bottom-6 bg-accent/60"
                :style="{
                    left: `${xFor(Date.parse(box.startsAt), props.range, props.width)}px`,
                    width: `${Math.max(1, boxWidth - 1)}px`,
                    height: `${Math.round((box.demand / peak) * 48)}px`,
                }"
                :title="`${Math.round(box.demand)}`"
                :aria-label="`${$t('Demand')}: ${Math.round(box.demand)}`"
            />
            <div
                v-for="box in props.demand"
                :key="`c-${box.startsAt}`"
                role="img"
                class="absolute bottom-0 h-5"
                :class="heat(box.collisionFactor)"
                :style="{
                    left: `${xFor(Date.parse(box.startsAt), props.range, props.width)}px`,
                    width: `${Math.max(1, boxWidth - 1)}px`,
                }"
                :title="`${Math.round(box.collision)} min`"
                :aria-label="`${$t('Collisions')}: ${Math.round(box.collision)} ${$t('min')}`"
            />
        </div>
    </div>
</template>

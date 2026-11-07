<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { TableCell } from '@/components/ui/table';

/**
 * The name cell of a checkpoint row (Checkpoints tab, ADR-0087): the name, its
 * pickup-point badge and the hint about a gap between the pickup station and
 * the pickup switch. The one-click fix is the page's to send: this only emits.
 */
defineProps<{
    row: Konventix.Admission.Data.CheckpointRowData;
    handOverDisabled: boolean;
}>();

const emit = defineEmits<{ handOver: [] }>();
</script>

<template>
    <TableCell class="font-medium">
        <span class="flex flex-wrap items-center gap-2">
            {{ row.name }}
            <Badge
                v-if="row.handsOverPickups"
                variant="outline"
                data-test="pickup-point-badge"
            >
                {{ $t('Pickup point') }}
            </Badge>
        </span>
        <p
            v-if="row.pickupHint === 'station_without_switch'"
            class="mt-1 flex flex-wrap items-center gap-2 text-sm font-normal text-text-muted"
            data-test="hint-station-without-switch"
        >
            {{
                $t(
                    'This checkpoint is at a pickup station, but its devices cannot hand over pickups.',
                )
            }}
            <Button
                type="button"
                size="sm"
                variant="secondary"
                :disabled="handOverDisabled"
                data-test="hint-hand-over"
                @click="emit('handOver')"
            >
                {{ $t('Hand over pickups here') }}
            </Button>
        </p>
        <p
            v-else-if="row.pickupHint === 'switch_without_station'"
            class="mt-1 text-sm font-normal text-text-muted"
            data-test="hint-switch-without-station"
        >
            {{
                $t(
                    'Its devices hand over pickups, but this checkpoint is not at a pickup station of the plan.',
                )
            }}
        </p>
    </TableCell>
</template>

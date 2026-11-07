<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { TableCell } from '@/components/ui/table';
import { plan } from '@/routes/admin/events/seating';
import { stationGone } from './checkpointStations';

/**
 * The station cell of a checkpoint row (D-ADM-09): the station the door
 * stands at with a link to the plan turned to it, or that it is gone.
 */
const props = defineProps<{
    row: Konventix.Admission.Data.CheckpointRowData;
    eventId: string;
}>();

/** The plan view, turned to the station (D-RES-03). */
function planUrl(station: Konventix.Admission.Data.StationData): string {
    return plan({ event: props.eventId }, { query: { station: station.id } })
        .url;
}
</script>

<template>
    <TableCell data-test="station-cell">
        <span v-if="row.stationId === null" class="text-text-muted">
            {{ $t('No station') }}
        </span>
        <span
            v-else-if="stationGone(row)"
            class="text-text-muted"
            data-test="station-gone"
        >
            <template v-if="row.station"> {{ row.station.name }} · </template>
            {{ $t('No longer on the plan') }}
        </span>
        <span v-else-if="row.station" class="grid">
            <span>
                {{ row.station.name }}
                <span class="text-text-muted">
                    · {{ row.station.typeLabel }}
                </span>
            </span>
            <Link
                :href="planUrl(row.station)"
                class="w-fit text-sm underline underline-offset-4 hover:text-accent"
                data-test="station-link"
            >
                {{ $t('Show on plan') }}
            </Link>
        </span>
    </TableCell>
</template>

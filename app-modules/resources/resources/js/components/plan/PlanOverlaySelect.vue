<script setup lang="ts">
import { useId } from 'vue';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { SeatOverlay } from './seatOverlays';
import { SEAT_OVERLAYS, isSeatOverlay, seatOverlayLabel } from './seatOverlays';

/**
 * What the seats of the organiser's plan say (F3d, D-RES-05): nothing, the
 * occupant's name, their team, or their competition status. A native select
 * beside the viewpoint select — a form control on a phone on the stage and a
 * keyboard user's stop, like the viewpoint — whose choice is part of the view
 * the URL and the device keep (`usePlanViewState`).
 */
const model = defineModel<SeatOverlay>({ required: true });

const id = useId();

function onChange(next: unknown): void {
    if (isSeatOverlay(next)) {
        model.value = next;
    }
}
</script>

<template>
    <div class="flex min-w-0 flex-col gap-1">
        <Label :for="id">{{ $t('Show on seats') }}</Label>
        <NativeSelect
            :id="id"
            class="min-w-44"
            :model-value="model"
            data-test="seat-overlay"
            @update:model-value="onChange"
        >
            <option
                v-for="overlay in SEAT_OVERLAYS"
                :key="overlay"
                :value="overlay"
            >
                {{ seatOverlayLabel(overlay) }}
            </option>
        </NativeSelect>
    </div>
</template>

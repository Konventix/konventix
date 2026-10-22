<script setup lang="ts">
import { computed, useId } from 'vue';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { stationTypeLabel } from './stationLabels';
import type { ViewpointRef } from './usePlanViewState';

/**
 * Where the organiser stands (D-RES-03): the plan's own orientation, then
 * every active station of the plan — the view turns so the station looks up —
 * then the saved views of the plan. A native select, so it is a form control
 * on a phone on the stage and a keyboard user's first stop. When the view was
 * turned or moved by hand it is "Own view" (not selectable, it is a state);
 * choosing the plan's orientation puts it back whole.
 */
type Station = Konventix.Resources.Data.StationData;
type Preset = Konventix.Resources.Data.PlanViewPresetData;

const props = defineProps<{
    stations: Station[];
    presets: Preset[];
    viewpoint: ViewpointRef | null;
    /** The plan's own orientation, whole: nothing was chosen or moved. */
    isDefault: boolean;
}>();

const emit = defineEmits<{ choose: [viewpoint: ViewpointRef | null] }>();

const id = useId();

const CUSTOM = 'custom';

const value = computed(() =>
    props.viewpoint !== null
        ? `${props.viewpoint.kind}:${props.viewpoint.id}`
        : props.isDefault
          ? ''
          : CUSTOM,
);

function onChange(next: unknown): void {
    if (typeof next !== 'string' || next === CUSTOM) {
        return;
    }

    if (next === '') {
        emit('choose', null);

        return;
    }

    const [kind, ...rest] = next.split(':');

    if (kind === 'station' || kind === 'preset') {
        emit('choose', { kind, id: rest.join(':') });
    }
}
</script>

<template>
    <div class="flex min-w-0 flex-col gap-1">
        <Label :for="id">{{ $t('Viewpoint') }}</Label>
        <NativeSelect
            :id="id"
            class="min-w-56"
            :model-value="value"
            @update:model-value="onChange"
        >
            <option value="">{{ $t('Plan orientation') }}</option>
            <option v-if="value === CUSTOM" :value="CUSTOM" disabled>
                {{ $t('Own view') }}
            </option>
            <optgroup v-if="stations.length > 0" :label="$t('Stations')">
                <option
                    v-for="station in stations"
                    :key="station.id"
                    :value="`station:${station.id}`"
                >
                    {{ station.name }} ({{ stationTypeLabel(station.type) }})
                </option>
            </optgroup>
            <optgroup v-if="presets.length > 0" :label="$t('Saved views')">
                <option
                    v-for="preset in presets"
                    :key="preset.id"
                    :value="`preset:${preset.id}`"
                >
                    {{ preset.name }}
                </option>
            </optgroup>
        </NativeSelect>
    </div>
</template>

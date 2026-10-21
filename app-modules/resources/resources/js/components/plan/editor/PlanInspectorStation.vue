<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { elementIndex } from '../geometry';
import { headingDirectionLabel, stationTypeLabel } from '../stationLabels';
import {
    headingDirection,
    rotationForHeading,
    STATION_TYPES,
    stationHeading,
} from '../stations';
import type { DraftElement, PlanElement, StationType } from './document';
import type { PlanStore } from './usePlanStore';

/**
 * The fields of a station (ADR-0086): type, heading and the active switch.
 * The name is the inspector's common "Name" field (it is the element's
 * `label`). The heading is the element's rotation — degrees clockwise from
 * the top edge of the plan, 0 looking up — and the line under it says in
 * words where the station looks, taking a rotated zone into account.
 */
const props = defineProps<{ store: PlanStore; element: PlanElement }>();

const store = props.store;

const index = computed(() => elementIndex(store.document.value));
const heading = computed(() => stationHeading(props.element, index.value));
const directionText = computed(
    () =>
        `${headingDirectionLabel(headingDirection(heading.value))} (${heading.value}°).`,
);

// Computed, not a module constant: the labels are catalog lookups (ADR-0068).
const presets = computed<
    { heading: number; label: string; description: string }[]
>(() => [
    {
        heading: 0,
        label: trans('Face up'),
        description: headingDirectionLabel('up'),
    },
    {
        heading: 90,
        label: trans('Face right'),
        description: headingDirectionLabel('right'),
    },
    {
        heading: 180,
        label: trans('Face down'),
        description: headingDirectionLabel('down'),
    },
    {
        heading: 270,
        label: trans('Face left'),
        description: headingDirectionLabel('left'),
    },
]);

function patch(field: string, apply: (element: DraftElement) => void): void {
    store.updateElement(props.element.id, `inspector:${field}`, apply);
}

function onType(event: Event): void {
    const value = (event.target as HTMLSelectElement).value as StationType;

    patch('stationType', (draft) => {
        draft.stationType = value;
    });
}

function onHeading(value: string | number | null): void {
    const parsed = Number(value);

    if (value === null || value === '' || !Number.isFinite(parsed)) {
        return;
    }

    patch('rotation', (draft) => {
        draft.rotation = parsed;
    });
}

function setHeading(target: number): void {
    const rotation = rotationForHeading(props.element, index.value, target);

    patch('rotation', (draft) => {
        draft.rotation = rotation;
    });
}
</script>

<template>
    <div class="flex flex-col gap-3">
        <div class="grid gap-1">
            <Label for="inspector-station-type">{{ $t('Station type') }}</Label>
            <NativeSelect
                id="inspector-station-type"
                :value="element.stationType ?? ''"
                :aria-invalid="element.stationType === null"
                @change="onType"
            >
                <option value="" disabled>{{ $t('Choose…') }}</option>
                <option v-for="type in STATION_TYPES" :key="type" :value="type">
                    {{ stationTypeLabel(type) }}
                </option>
            </NativeSelect>
        </div>

        <div class="grid gap-1">
            <Label for="inspector-heading">{{ $t('Heading (°)') }}</Label>
            <Input
                id="inspector-heading"
                type="number"
                step="0.5"
                :model-value="element.rotation"
                aria-describedby="inspector-heading-hint"
                @update:model-value="onHeading"
            />
            <p
                id="inspector-heading-hint"
                class="text-xs text-text-muted"
                data-heading-hint
            >
                {{ directionText }}
                {{
                    $t(
                        '0° looks to the top of the plan, 90° to the right; the arrow on the plan shows it.',
                    )
                }}
            </p>
            <div
                class="flex flex-wrap gap-2"
                role="group"
                :aria-label="$t('Set the heading')"
            >
                <Button
                    v-for="preset in presets"
                    :key="preset.heading"
                    type="button"
                    variant="outline"
                    size="sm"
                    :aria-pressed="heading === preset.heading"
                    :aria-label="preset.description"
                    @click="setHeading(preset.heading)"
                >
                    {{ preset.label }}
                </Button>
            </div>
        </div>

        <label class="flex items-center gap-2 text-sm text-text">
            <Checkbox
                :model-value="element.active !== false"
                @update:model-value="
                    (value) =>
                        patch('active', (draft) => {
                            draft.active = value === true;
                        })
                "
            />
            {{ $t('Active (offered to people)') }}
        </label>
    </div>
</template>

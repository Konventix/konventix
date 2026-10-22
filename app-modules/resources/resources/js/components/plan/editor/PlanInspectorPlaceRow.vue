<script setup lang="ts">
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { PlanElement } from './document';
import { rowPositions } from './rowOrder';
import type { PlanStore } from './usePlanStore';

/**
 * The row of one selected place (ADR-0090, D-RES-09): which row it is in
 * (one field, so at most one), where it sits there in the natural order of
 * the refs — the position the save will store — and the way to put it into
 * another row, or out of every row. "Select row" selects all the row's
 * places, which opens the row's own panel.
 */
const props = defineProps<{ store: PlanStore; element: PlanElement }>();

const emit = defineEmits<{ assign: [rowId: string | null] }>();

const store = props.store;

const position = computed(
    () => rowPositions(store.document.value).get(props.element.id) ?? null,
);
const row = computed(
    () =>
        store.document.value.seatRows.find(
            (entry) => entry.id === props.element.seatRowId,
        ) ?? null,
);

function onChange(event: Event): void {
    const value = (event.target as HTMLSelectElement).value;

    emit('assign', value === '' ? null : value);
}
</script>

<template>
    <div class="grid gap-1" data-plan-inspector-place-row>
        <Label for="inspector-place-row">{{ $t('Row') }}</Label>
        <NativeSelect
            id="inspector-place-row"
            :value="element.seatRowId ?? ''"
            @change="onChange"
        >
            <option value="">{{ $t('— none —') }}</option>
            <option
                v-for="entry in store.document.value.seatRows"
                :key="entry.id"
                :value="entry.id"
            >
                {{ entry.label }}
            </option>
        </NativeSelect>
        <p v-if="position !== null" class="text-xs text-text-muted">
            {{
                $t('Position :position of :count in the row', {
                    position: String(position.position),
                    count: String(position.count),
                })
            }}
        </p>
        <div v-if="row !== null">
            <Button
                type="button"
                variant="outline"
                size="sm"
                @click="store.selectRow(row.id)"
            >
                {{ $t('Select row') }}
            </Button>
        </div>
    </div>
</template>

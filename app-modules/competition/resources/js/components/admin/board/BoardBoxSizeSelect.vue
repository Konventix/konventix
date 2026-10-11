<script setup lang="ts">
import { NativeSelect } from '@/components/ui/native-select';
/**
 * The board's demand-box size (board design §7.2): 15/30/60 minutes, split
 * out of `Board.vue` (Task 31's review) rather than grown inline — the page
 * is already at its size budget. `change` fires after the model updates, so
 * the caller can refetch the board at the new box size without also owning
 * the parsing.
 */
const model = defineModel<number>({ required: true });
const emit = defineEmits<{ change: [] }>();

function onChange(value: string): void {
    model.value = Number(value);
    emit('change');
}
</script>

<template>
    <NativeSelect
        class="h-8 px-2"
        :aria-label="$t('Box')"
        :value="model"
        @change="onChange(($event.target as HTMLSelectElement).value)"
    >
        <option value="15">{{ 15 }}</option>
        <option value="30">{{ 30 }}</option>
        <option value="60">{{ 60 }}</option>
    </NativeSelect>
</template>

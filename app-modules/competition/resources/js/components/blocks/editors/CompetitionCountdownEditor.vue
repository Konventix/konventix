<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';
import CompetitionPicker from './CompetitionPicker.vue';

/**
 * Editor half of the "Signup countdown" block (D-CMP-46): the competition
 * whose signup close it counts down to, from the editor-context options, and
 * an optional label above the timer.
 */
type Data = Konventix.Competition.Data.Blocks.CompetitionCountdownBlockData;
type Options = Konventix.Competition.Data.Blocks.CompetitionBlockOptionsData;

const props = defineProps<BlockEditorProps<Data, Options>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();
</script>

<template>
    <div class="grid gap-4">
        <CompetitionPicker
            :model-value="props.modelValue.competitionId"
            :options="props.options"
            :error="props.errors.competitionId"
            @update:model-value="(v) => set('competitionId', v)"
        />

        <div class="grid gap-2">
            <Label :for="`${id}-label`">{{ $t('Label (optional)') }}</Label>
            <Input
                :id="`${id}-label`"
                :model-value="props.modelValue.label ?? ''"
                :placeholder="$t('Signup closes in')"
                @update:model-value="(v) => set('label', String(v) || null)"
            />
            <InputError :message="props.errors.label" />
        </div>
    </div>
</template>

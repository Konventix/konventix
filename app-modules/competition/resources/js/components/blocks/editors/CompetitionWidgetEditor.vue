<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';
import CompetitionPicker from './CompetitionPicker.vue';

/**
 * Editor half of the "Competition" block (D-CMP-46): one competition of the
 * page's brand, from the editor-context options, and an optional heading (the
 * competition's name when empty).
 */
type Data = Konventix.Competition.Data.Blocks.CompetitionWidgetBlockData;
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
            <Label :for="`${id}-heading`">{{ $t('Heading (optional)') }}</Label>
            <Input
                :id="`${id}-heading`"
                :model-value="props.modelValue.heading ?? ''"
                :placeholder="$t('Defaults to the competition’s name')"
                @update:model-value="(v) => set('heading', String(v) || null)"
            />
            <InputError :message="props.errors.heading" />
        </div>
    </div>
</template>

<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';
import EventPicker from './EventPicker.vue';

/**
 * Editor half of the "Competitions of an event" block (D-CMP-46): one event
 * of the page's brand, from the editor-context options, and an optional
 * heading (the event's name when empty).
 */
type Data = Konventix.Competition.Data.Blocks.CompetitionListBlockData;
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
        <EventPicker
            :model-value="props.modelValue.eventId"
            :options="props.options"
            :error="props.errors.eventId"
            @update:model-value="(v) => set('eventId', v)"
        />

        <div class="grid gap-2">
            <Label :for="`${id}-heading`">{{ $t('Heading (optional)') }}</Label>
            <Input
                :id="`${id}-heading`"
                :model-value="props.modelValue.heading ?? ''"
                :placeholder="$t('Defaults to the event’s name')"
                @update:model-value="(v) => set('heading', String(v) || null)"
            />
            <InputError :message="props.errors.heading" />
        </div>
    </div>
</template>

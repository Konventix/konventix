<script setup lang="ts">
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * The event field of the competition list block (D-CMP-46): the page brand's
 * events that have competitions, from the editor-context hook (`options`),
 * with the reason a public page would show nothing named before the page goes
 * live — an event that is not publicly listed. A stored id the options no
 * longer hold is offered as "Unknown event" so saving does not silently drop it.
 */
type Options = Konventix.Competition.Data.Blocks.CompetitionBlockOptionsData;

const props = defineProps<{
    modelValue: string;
    options?: Options;
    error?: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const id = useId();

const events = computed(() => props.options?.events ?? []);

const current = computed(
    () => events.value.find((choice) => choice.id === props.modelValue) ?? null,
);

const unknownStored = computed(
    () =>
        props.modelValue !== '' &&
        current.value === null &&
        props.options !== undefined,
);
</script>

<template>
    <div class="grid gap-2">
        <Label :for="`${id}-event`">{{ $t('Event') }}</Label>
        <NativeSelect
            :id="`${id}-event`"
            :model-value="props.modelValue"
            @update:model-value="(v) => emit('update:modelValue', String(v))"
        >
            <option value="">{{ $t('Choose an event') }}</option>
            <option v-if="unknownStored" :value="props.modelValue">
                {{ $t('Unknown event') }}
            </option>
            <option
                v-for="choice in events"
                :key="choice.id"
                :value="choice.id"
            >
                {{ choice.name }}
            </option>
        </NativeSelect>
        <p
            v-if="props.options === undefined || events.length === 0"
            class="text-sm text-text-muted"
        >
            {{ $t('No event of this brand has competitions yet.') }}
        </p>
        <p
            v-if="current && !current.listed"
            role="status"
            class="text-sm text-warning"
        >
            {{
                $t(
                    'This event is not publicly listed, so the block shows nothing.',
                )
            }}
        </p>
        <InputError :message="props.error" />
    </div>
</template>

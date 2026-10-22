<script setup lang="ts">
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * The competition field every Competition block editor shares (D-CMP-46):
 * the page brand's competitions from the editor-context hook (`options`),
 * grouped by event in the order the server sent them, with the two reasons a
 * public page would show nothing named before the page goes live — a draft,
 * and an event that is not publicly listed. A stored id the options no longer
 * hold is offered as "Unknown competition" so saving does not silently drop it.
 */
type Options = Konventix.Competition.Data.Blocks.CompetitionBlockOptionsData;

const props = defineProps<{
    modelValue: string;
    options?: Options;
    error?: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const id = useId();

const competitions = computed(() => props.options?.competitions ?? []);

const current = computed(
    () =>
        competitions.value.find((choice) => choice.id === props.modelValue) ??
        null,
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
        <Label :for="`${id}-competition`">{{ $t('Competition') }}</Label>
        <NativeSelect
            :id="`${id}-competition`"
            :model-value="props.modelValue"
            @update:model-value="(v) => emit('update:modelValue', String(v))"
        >
            <option value="">{{ $t('Choose a competition') }}</option>
            <option v-if="unknownStored" :value="props.modelValue">
                {{ $t('Unknown competition') }}
            </option>
            <option
                v-for="choice in competitions"
                :key="choice.id"
                :value="choice.id"
            >
                {{
                    choice.eventName
                        ? `${choice.name} · ${choice.eventName}`
                        : choice.name
                }}
            </option>
        </NativeSelect>
        <p
            v-if="props.options === undefined || competitions.length === 0"
            class="text-sm text-text-muted"
        >
            {{ $t('This brand has no competitions yet.') }}
        </p>
        <p
            v-if="current && current.status === 'draft'"
            role="status"
            class="text-sm text-warning"
        >
            {{
                $t(
                    'This competition is not published, so the block shows nothing.',
                )
            }}
        </p>
        <p
            v-else-if="current && !current.listed"
            role="status"
            class="text-sm text-warning"
        >
            {{
                $t(
                    'This competition’s event is not publicly listed, so the block shows nothing.',
                )
            }}
        </p>
        <InputError :message="props.error" />
    </div>
</template>

<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { BlockEditorProps } from '@/types/blocks';

type Data = Konventix.Event.Data.Blocks.EventHeroBlockData;

const props = defineProps<BlockEditorProps<Data>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();
</script>

<template>
    <div class="grid gap-4">
        <div class="grid gap-2">
            <Label :for="`${id}-event`">{{ $t('Event') }}</Label>
            <NativeSelect
                :id="`${id}-event`"
                :value="props.modelValue.eventId"
                @change="
                    set('eventId', ($event.target as HTMLSelectElement).value)
                "
            >
                <option value="">{{ $t('Choose an event') }}</option>
                <option
                    v-for="event in props.context.events"
                    :key="event.id"
                    :value="event.id"
                >
                    {{ event.name }}
                </option>
            </NativeSelect>
            <InputError :message="props.errors.eventId" />
            <p
                v-if="props.context.events.length === 0"
                class="text-sm text-text-muted"
            >
                {{ $t('No events on this brand yet.') }}
            </p>
        </div>

        <div class="grid gap-1">
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    :checked="props.modelValue.showCapacity === true"
                    :aria-describedby="`${id}-capacity-hint`"
                    data-test="show-capacity"
                    @change="
                        set(
                            'showCapacity',
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                {{ $t('Show capacity bar') }}
            </label>
            <p :id="`${id}-capacity-hint`" class="text-sm text-text-muted">
                {{
                    $t(
                        'Shows the share of seats taken as a bar. Seats are counted like in the Ticket sales block. Nothing is shown for an event without a seat limit or one that is not publicly listed.',
                    )
                }}
            </p>
            <InputError :message="props.errors.showCapacity" />
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { BlockEditorProps } from '@/types/blocks';

/**
 * Editor half of the `public-seatplan` block (D-RES-07): an event, one of its
 * published plans — the options arrive through the editor-context hook
 * (`Konventix\Resources\Blocks\PublicSeatplanBlock::editorContext()`), so
 * nothing is fetched here and `options` may be absent — and what of the plan
 * the page shows: the key, the stations, the annotations. One plan per block;
 * a second floor is a second block. An event that is not publicly listed yet
 * is said out loud, because the block then shows nothing.
 */
type Data = Konventix.Resources.Data.PublicSeatplanBlockData;
type Options = Konventix.Resources.Data.PublicSeatplanEditorOptionsData;

const props = defineProps<BlockEditorProps<Data, Options>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();

const plans = computed(() =>
    (props.options?.plans ?? []).filter(
        (plan) => plan.eventId === props.modelValue.eventId,
    ),
);

/**
 * The events that have a published plan to show — the others have nothing to
 * pick — and the one already stored, so a block never loses sight of its own
 * event when that event has since lost its plans.
 */
const events = computed(() => {
    const withPlans = new Set(
        (props.options?.plans ?? []).map((plan) => plan.eventId),
    );

    return props.context.events.filter(
        (event) =>
            withPlans.has(event.id) || event.id === props.modelValue.eventId,
    );
});

const current = computed(
    () =>
        (props.options?.plans ?? []).find(
            (plan) => plan.id === props.modelValue.planId,
        ) ?? null,
);

const unknownStored = computed(
    () =>
        props.modelValue.planId !== '' &&
        current.value === null &&
        props.options !== undefined,
);

function pickEvent(eventId: string): void {
    // A plan of another event no longer fits: start the plan choice over.
    emit('update:modelValue', {
        ...props.modelValue,
        eventId,
        planId: '',
    });
}

function planLabel(plan: (typeof plans.value)[number]): string {
    return plan.floorLabel ? `${plan.name} — ${plan.floorLabel}` : plan.name;
}
</script>

<template>
    <div class="grid gap-4">
        <div class="grid gap-2">
            <Label :for="`${id}-event`">{{ $t('Event') }}</Label>
            <NativeSelect
                :id="`${id}-event`"
                :value="props.modelValue.eventId"
                @change="pickEvent(($event.target as HTMLSelectElement).value)"
            >
                <option value="">{{ $t('Choose an event') }}</option>
                <option
                    v-for="event in events"
                    :key="event.id"
                    :value="event.id"
                >
                    {{ event.name }}
                </option>
            </NativeSelect>
            <InputError :message="props.errors.eventId" />
            <p
                v-if="events.length === 0"
                class="text-sm text-text-muted"
                role="status"
            >
                {{
                    $t(
                        'No event of this brand has a published seating plan yet.',
                    )
                }}
            </p>
        </div>

        <div class="grid gap-2">
            <Label :for="`${id}-plan`">{{ $t('Seating plan') }}</Label>
            <NativeSelect
                :id="`${id}-plan`"
                :value="props.modelValue.planId"
                :disabled="props.modelValue.eventId === ''"
                @change="
                    set('planId', ($event.target as HTMLSelectElement).value)
                "
            >
                <option value="">{{ $t('Choose a plan') }}</option>
                <option v-if="unknownStored" :value="props.modelValue.planId">
                    {{ $t('Unknown or unpublished plan') }}
                </option>
                <option v-for="plan in plans" :key="plan.id" :value="plan.id">
                    {{ planLabel(plan) }}
                </option>
            </NativeSelect>
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Only published plans are listed. Several floors are several blocks.',
                    )
                }}
            </p>
            <p
                v-if="current && !current.eventListed"
                role="status"
                class="text-sm text-warning"
            >
                {{
                    $t(
                        'This event is not publicly listed, so the block shows nothing.',
                    )
                }}
            </p>
            <InputError :message="props.errors.planId" />
        </div>

        <label class="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                :checked="props.modelValue.showLegend"
                @change="
                    set(
                        'showLegend',
                        ($event.target as HTMLInputElement).checked,
                    )
                "
            />
            {{ $t('Show the key (categories and place status)') }}
        </label>
        <label class="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                :checked="props.modelValue.showStations"
                @change="
                    set(
                        'showStations',
                        ($event.target as HTMLInputElement).checked,
                    )
                "
            />
            {{ $t('Show stations (check-in, infopoint, …)') }}
        </label>
        <label class="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                :checked="props.modelValue.showAnnotations"
                @change="
                    set(
                        'showAnnotations',
                        ($event.target as HTMLInputElement).checked,
                    )
                "
            />
            {{ $t('Show annotations') }}
        </label>
    </div>
</template>

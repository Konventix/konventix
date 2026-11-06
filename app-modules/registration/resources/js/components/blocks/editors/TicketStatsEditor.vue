<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { BlockEditorProps } from '@/types/blocks';
import {
    editorSummary,
    namesAHiddenType,
    typesOfEvent,
    withTypeToggled,
} from '../../../lib/ticketStatsEditor';

/**
 * Editor half of the `ticket-stats` block (D-REG-25, D-REG-26): the event
 * (the composer's shared `context.events`), the registration types of that
 * event (this block's own `options`, filled by the editor-context hook —
 * nothing is fetched here), whether the block is one event-wide sum or one
 * line per type, how much it tells (exact numbers or the status alone, with
 * the "only a few left" threshold) and an optional label.
 *
 * There is no live preview: the page's figures come from the ledger at render
 * time, so the editor shows a placeholder with one sentence on what the block
 * will show.
 */
type Data = Konventix.Registration.Data.TicketStatsBlockData;
type Options = Konventix.Registration.Data.TicketStatsEditorOptionsData;

const props = defineProps<BlockEditorProps<Data, Options>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function patch(changes: Partial<Data>): void {
    emit('update:modelValue', { ...props.modelValue, ...changes });
}

const id = useId();

const available = computed(() =>
    typesOfEvent(props.options, props.modelValue.eventId),
);

const eventName = computed(
    () =>
        props.context.events.find(
            (event) => event.id === props.modelValue.eventId,
        )?.name ?? null,
);

const summary = computed(() =>
    editorSummary(props.modelValue, eventName.value, available.value),
);

const namesHidden = computed(
    () =>
        props.modelValue.mode === 'types' &&
        namesAHiddenType(available.value, props.modelValue.registrationTypeIds),
);

const idsError = computed(
    () =>
        Object.entries(props.errors).find(([key]) =>
            key.startsWith('registrationTypeIds'),
        )?.[1],
);

function pickEvent(eventId: string): void {
    // The types belong to the event: another event starts with none picked.
    patch({ eventId, registrationTypeIds: [] });
}

function toggle(typeId: string, checked: boolean): void {
    patch({
        registrationTypeIds: withTypeToggled(
            available.value,
            props.modelValue.registrationTypeIds,
            typeId,
            checked,
        ),
    });
}

function visibilityLabel(
    visibility: Konventix.Registration.Enums.RegistrationVisibility,
): string | null {
    if (visibility === 'link') {
        return trans('Link only');
    }

    return visibility === 'invite_only' ? trans('Invitation only') : null;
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

        <fieldset class="grid gap-2">
            <legend class="text-sm font-medium text-text">
                {{ $t('What to show') }}
            </legend>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="radio"
                    :name="`${id}-mode`"
                    value="event"
                    :checked="props.modelValue.mode === 'event'"
                    @change="patch({ mode: 'event' })"
                />
                {{ $t('One sum for the whole event') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="radio"
                    :name="`${id}-mode`"
                    value="types"
                    :checked="props.modelValue.mode === 'types'"
                    @change="patch({ mode: 'types' })"
                />
                {{ $t('One line per registration type') }}
            </label>
            <InputError :message="props.errors.mode" />
        </fieldset>

        <fieldset v-if="props.modelValue.eventId !== ''" class="grid gap-2">
            <legend class="text-sm font-medium text-text">
                {{
                    props.modelValue.mode === 'types'
                        ? $t('Registration types to list')
                        : $t('Count only these registration types')
                }}
            </legend>
            <p
                v-if="props.modelValue.mode === 'event'"
                class="text-sm text-text-muted"
            >
                {{
                    $t(
                        'Nothing ticked counts every registration type of the event.',
                    )
                }}
            </p>
            <p v-if="available.length === 0" class="text-sm text-text-muted">
                {{
                    $t(
                        'This event has no registration types that grant an admission or a seat yet.',
                    )
                }}
            </p>
            <label
                v-for="type in available"
                :key="type.id"
                class="flex items-center gap-2 text-sm"
            >
                <input
                    type="checkbox"
                    :checked="
                        props.modelValue.registrationTypeIds.includes(type.id)
                    "
                    @change="
                        toggle(
                            type.id,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                <span class="min-w-0 break-words">{{ type.name }}</span>
                <span
                    v-if="visibilityLabel(type.visibility)"
                    class="rounded-controls-pill bg-surface-muted px-2 py-0.5 text-xs text-text-muted"
                    >{{ visibilityLabel(type.visibility) }}</span
                >
            </label>
            <div
                v-if="
                    available.length > 0 ||
                    props.modelValue.registrationTypeIds.length > 0
                "
                class="flex flex-wrap gap-2"
            >
                <Button
                    v-if="available.length > 0"
                    type="button"
                    variant="secondary"
                    size="sm"
                    @click="
                        patch({
                            registrationTypeIds: available.map(
                                (type) => type.id,
                            ),
                        })
                    "
                >
                    {{ $t('Tick all') }}
                </Button>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    :disabled="
                        props.modelValue.registrationTypeIds.length === 0
                    "
                    @click="patch({ registrationTypeIds: [] })"
                >
                    {{ $t('Clear') }}
                </Button>
            </div>
            <p v-if="namesHidden" class="text-sm text-warning">
                {{
                    $t(
                        'A type reachable by link or invitation only is named on the public page.',
                    )
                }}
            </p>
            <InputError :message="idsError" />
        </fieldset>

        <fieldset class="grid gap-2">
            <legend class="text-sm font-medium text-text">
                {{ $t('How much to tell') }}
            </legend>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="radio"
                    :name="`${id}-display`"
                    value="numbers"
                    :checked="props.modelValue.display === 'numbers'"
                    @change="patch({ display: 'numbers' })"
                />
                {{ $t('Exact numbers with a bar') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="radio"
                    :name="`${id}-display`"
                    value="status"
                    :checked="props.modelValue.display === 'status'"
                    @change="patch({ display: 'status' })"
                />
                {{ $t('Status only: available, only a few left, sold out') }}
            </label>
            <InputError :message="props.errors.display" />
        </fieldset>

        <div class="grid gap-2">
            <Label :for="`${id}-threshold`">{{
                $t('“Only a few left” at or below')
            }}</Label>
            <Input
                :id="`${id}-threshold`"
                type="number"
                min="0"
                max="100000"
                :model-value="props.modelValue.fewLeftThreshold"
                @update:model-value="
                    (v) =>
                        patch({
                            fewLeftThreshold: Math.min(
                                100000,
                                Math.max(0, Math.trunc(Number(v)) || 0),
                            ),
                        })
                "
            />
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Places left. 0 never says “only a few left”; no more than half of a type’s places counts.',
                    )
                }}
            </p>
            <InputError :message="props.errors.fewLeftThreshold" />
        </div>

        <div class="grid gap-2">
            <Label :for="`${id}-label`">{{ $t('Heading (optional)') }}</Label>
            <Input
                :id="`${id}-label`"
                :model-value="props.modelValue.label ?? ''"
                :placeholder="$t('Defaults to the event’s name')"
                @update:model-value="(v) => patch({ label: String(v) || null })"
            />
            <InputError :message="props.errors.label" />
        </div>

        <div
            class="grid gap-1 rounded-surfaces edge-surfaces-dashed border-border p-4"
            data-test="ticket-stats-placeholder"
        >
            <p class="text-sm font-medium text-text">
                {{ $t('Ticket sales') }}
            </p>
            <p class="text-sm text-text-muted">{{ summary }}</p>
            <p class="text-xs text-text-muted">
                {{ $t('The figures are read when the page is shown.') }}
            </p>
        </div>
    </div>
</template>

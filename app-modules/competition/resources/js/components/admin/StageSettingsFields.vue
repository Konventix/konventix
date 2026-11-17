<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import GrandPrixSettingsFields from './GrandPrixSettingsFields.vue';

/**
 * A stage's typed per-format settings (board design §9.3): best-of for
 * every format that plays matches, Swiss's round count, a group stage's
 * size and count. One component so the add-stage form and a later editor
 * never grow two copies of the same inputs (final review I7).
 *
 * `modelValue` is the stage's raw `settings` JSON (or null); this only ever
 * touches the keys it renders and leaves everything else — including a
 * format's other settings, such as leaderboard's — untouched.
 */
const props = defineProps<{
    format: string;
    modelValue: Record<string, any> | null;
    errors?: Record<string, string | undefined>;
    /** `settings` on the add-stage form, `stageSettings` on the competition form. */
    errorPrefix?: string;
    /** A drawn bracket's settings are frozen (#774). */
    disabled?: boolean;
}>();

function error(key: string): string | undefined {
    return props.errors?.[`${props.errorPrefix ?? 'settings'}.${key}`];
}

const emit = defineEmits<{
    'update:modelValue': [value: Record<string, any> | null];
}>();

function set(key: string, value: number | null): void {
    const next: Record<string, any> = { ...(props.modelValue ?? {}) };

    if (value === null) {
        delete next[key];
    } else {
        next[key] = value;
    }

    emit('update:modelValue', Object.keys(next).length === 0 ? null : next);
}

function asNumber(value: string | number | null): number | null {
    if (value === null || value === '') {
        return null;
    }

    const parsed = Number(value);

    return Number.isNaN(parsed) ? null : parsed;
}

const bestOf = computed(
    () => (props.modelValue?.best_of as number | undefined) ?? null,
);
const totalRounds = computed(
    () => (props.modelValue?.total_rounds as number | undefined) ?? null,
);
const groupSize = computed(
    () => (props.modelValue?.group_size as number | undefined) ?? null,
);
const groupCount = computed(
    () => (props.modelValue?.group_count as number | undefined) ?? null,
);

const showsBestOf = computed(() => props.format !== 'leaderboard');
const showsSwissRounds = computed(() => props.format === 'swiss');
const showsGroupShape = computed(() => props.format === 'group_stage');
</script>

<template>
    <GrandPrixSettingsFields
        v-if="props.format === 'grand_prix'"
        :model-value="props.modelValue"
        :errors="props.errors"
        :error-prefix="props.errorPrefix"
        @update:model-value="(value) => emit('update:modelValue', value)"
    />
    <div
        v-else-if="showsBestOf || showsSwissRounds || showsGroupShape"
        class="grid gap-3 sm:grid-cols-2"
    >
        <div v-if="showsBestOf" class="grid gap-1">
            <Label :for="`${format}-best-of`">{{ $t('Best of') }}</Label>
            <Input
                :id="`${format}-best-of`"
                type="number"
                min="1"
                :disabled="props.disabled"
                :model-value="bestOf"
                @update:model-value="(value) => set('best_of', asNumber(value))"
            />
            <InputError :message="error('best_of')" />
        </div>
        <div v-if="showsSwissRounds" class="grid gap-1">
            <Label :for="`${format}-total-rounds`">{{ $t('Rounds') }}</Label>
            <Input
                :id="`${format}-total-rounds`"
                type="number"
                min="1"
                :placeholder="$t('Automatic')"
                :disabled="props.disabled"
                :model-value="totalRounds"
                @update:model-value="
                    (value) => set('total_rounds', asNumber(value))
                "
            />
            <InputError :message="error('total_rounds')" />
        </div>
        <div v-if="showsGroupShape" class="grid gap-1">
            <Label :for="`${format}-group-size`">{{ $t('Group size') }}</Label>
            <Input
                :id="`${format}-group-size`"
                type="number"
                min="2"
                :disabled="props.disabled"
                :model-value="groupSize"
                @update:model-value="
                    (value) => set('group_size', asNumber(value))
                "
            />
            <InputError :message="error('group_size')" />
        </div>
        <div v-if="showsGroupShape" class="grid gap-1">
            <Label :for="`${format}-group-count`">{{
                $t('Number of groups')
            }}</Label>
            <Input
                :id="`${format}-group-count`"
                type="number"
                min="1"
                :placeholder="$t('Automatic')"
                :disabled="props.disabled"
                :model-value="groupCount"
                @update:model-value="
                    (value) => set('group_count', asNumber(value))
                "
            />
            <InputError :message="error('group_count')" />
        </div>
    </div>
</template>

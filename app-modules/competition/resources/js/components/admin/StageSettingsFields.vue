<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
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
 *
 * A Swiss stage also takes its late-entry rules and whether a game may end
 * level (#793, D-CMP-64): these stay editable once the stage is drawn, the
 * organizer decides them while the event runs. Where the form knows the field
 * size it says how many rounds an automatic count gives, and warns (a hint,
 * not an error) when late entry reaches past the last round (#797).
 */
const props = defineProps<{
    format: string;
    modelValue: Record<string, any> | null;
    errors?: Record<string, string | undefined>;
    /** `settings` on the add-stage form, `stageSettings` on the competition form. */
    errorPrefix?: string;
    /** A drawn bracket's settings are frozen (#774). */
    disabled?: boolean;
    /** How many entries the stage will be drawn from, where the form knows (#797). */
    fieldSize?: number | null;
}>();

function error(key: string): string | undefined {
    return props.errors?.[`${props.errorPrefix ?? 'settings'}.${key}`];
}

const emit = defineEmits<{
    'update:modelValue': [value: Record<string, any> | null];
}>();

function set(key: string, value: number | boolean | null): void {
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

const lateEntryUntil = computed(
    () =>
        (props.modelValue?.late_entry_until_round as number | undefined) ??
        null,
);
const missedRoundPoints = computed(() =>
    String((props.modelValue?.missed_round_points as number | undefined) ?? 0),
);
const allowsDraws = computed(() => props.modelValue?.allow_draws === true);

/** The stage's round count as the server reads it (D-CMP-67): the setting, else ceil(log2 n). */
const roundCount = computed<number | null>(() => {
    if (totalRounds.value !== null && totalRounds.value > 0) {
        return totalRounds.value;
    }

    const size = props.fieldSize ?? 0;

    return size >= 2 ? Math.ceil(Math.log2(size)) : null;
});

/** Only the automatic count needs explaining; a typed one is in the field. */
const automaticRoundsHint = computed(() =>
    (totalRounds.value === null || totalRounds.value <= 0) &&
    roundCount.value !== null
        ? trans(
              ':players players: :rounds rounds. Set the number of rounds for more.',
              {
                  players: String(props.fieldSize),
                  rounds: String(roundCount.value),
              },
          )
        : null,
);

const lateEntryHint = computed(() =>
    lateEntryUntil.value !== null &&
    roundCount.value !== null &&
    lateEntryUntil.value > roundCount.value
        ? trans(
              'The stage has only :rounds rounds, so late entry ends with round :rounds, not round :until. Set the number of rounds for more.',
              {
                  rounds: String(roundCount.value),
                  until: String(lateEntryUntil.value),
              },
          )
        : null,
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
            <p
                v-if="automaticRoundsHint !== null"
                class="text-sm text-text-muted"
            >
                {{ automaticRoundsHint }}
            </p>
            <InputError :message="error('total_rounds')" />
        </div>
        <template v-if="showsSwissRounds">
            <div class="grid gap-1">
                <Label :for="`${format}-late-entry`">{{
                    $t('Late entry until round')
                }}</Label>
                <Input
                    :id="`${format}-late-entry`"
                    type="number"
                    min="2"
                    :placeholder="$t('Off')"
                    :model-value="lateEntryUntil"
                    @update:model-value="
                        (value) =>
                            set('late_entry_until_round', asNumber(value))
                    "
                />
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Somebody added at the desk after the draw joins from the next round that is not paired yet, up to this round. Empty means nobody joins late.',
                        )
                    }}
                </p>
                <p
                    v-if="lateEntryHint !== null"
                    class="text-sm text-text-muted"
                    role="status"
                >
                    {{ lateEntryHint }}
                </p>
                <InputError :message="error('late_entry_until_round')" />
            </div>
            <div class="grid gap-1">
                <Label :for="`${format}-missed-points`">{{
                    $t('Points for a missed round')
                }}</Label>
                <NativeSelect
                    :id="`${format}-missed-points`"
                    class="h-8 px-2"
                    :model-value="missedRoundPoints"
                    @update:model-value="
                        (value) => set('missed_round_points', Number(value))
                    "
                >
                    <option value="0">{{ $t('0 points') }}</option>
                    <option value="0.5">{{ $t('Half a point') }}</option>
                </NativeSelect>
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'What a late entrant scores for each round they missed. For the tiebreak a missed round counts like an unplayed bye.',
                        )
                    }}
                </p>
                <InputError :message="error('missed_round_points')" />
            </div>
            <div class="grid gap-1 sm:col-span-2">
                <label
                    :for="`${format}-allow-draws`"
                    class="flex items-center gap-2 text-sm"
                >
                    <input
                        :id="`${format}-allow-draws`"
                        type="checkbox"
                        :checked="allowsDraws"
                        @change="
                            (event) =>
                                set(
                                    'allow_draws',
                                    (event.target as HTMLInputElement).checked
                                        ? true
                                        : null,
                                )
                        "
                    />
                    {{ $t('A game may end in a draw') }}
                </label>
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'A draw is half a point. It also needs the discipline to allow draws.',
                        )
                    }}
                </p>
                <InputError :message="error('allow_draws')" />
            </div>
        </template>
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

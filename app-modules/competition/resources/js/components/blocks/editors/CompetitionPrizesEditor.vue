<script setup lang="ts">
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { BlockEditorProps } from '@/types/blocks';
import { useCompetitionChoices } from './useCompetitionChoices';

/**
 * Editor half of the "Competition prizes" block (competition sponsors and
 * prizes design §5): one competition of the page's brand, an optional
 * heading (the competition's name when empty), and whether its sponsors are
 * shown. A draft renders nothing; the editor says so.
 */
type Data = Konventix.Competition.Data.Blocks.CompetitionPrizesBlockData;

const props = defineProps<BlockEditorProps<Data>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();
const { choices, loading, failed } = useCompetitionChoices(
    () => props.context.brandId ?? null,
);

const current = computed(
    () =>
        choices.value.find(
            (choice) => choice.id === props.modelValue.competitionId,
        ) ?? null,
);

const unknownStored = computed(
    () =>
        props.modelValue.competitionId !== '' &&
        current.value === null &&
        !loading.value,
);
</script>

<template>
    <div class="grid gap-4">
        <div class="grid gap-2">
            <Label :for="`${id}-competition`">{{ $t('Competition') }}</Label>
            <NativeSelect
                :id="`${id}-competition`"
                :model-value="props.modelValue.competitionId"
                @update:model-value="(v) => set('competitionId', String(v))"
            >
                <option value="">{{ $t('Choose a competition') }}</option>
                <option
                    v-if="unknownStored"
                    :value="props.modelValue.competitionId"
                >
                    {{ $t('Unknown competition') }}
                </option>
                <option
                    v-for="choice in choices"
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
            <p v-if="loading" class="text-sm text-text-muted">
                {{ $t('Loading…') }}
            </p>
            <p v-else-if="failed" class="text-sm text-danger">
                {{ $t('The competitions could not be loaded.') }}
            </p>
            <p v-else-if="choices.length === 0" class="text-sm text-text-muted">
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
            <InputError :message="props.errors.competitionId" />
        </div>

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

        <label class="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                :checked="props.modelValue.showSponsors"
                @change="
                    set(
                        'showSponsors',
                        ($event.target as HTMLInputElement).checked,
                    )
                "
            />
            {{ $t('Show the competition’s sponsors') }}
        </label>
    </div>
</template>

<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';
import CompetitionPicker from './CompetitionPicker.vue';

/**
 * Editor half of the "Participants" block (D-CMP-46): one competition of the
 * page's brand, an optional heading (the competition's name when empty), and
 * whether the players are listed under each team — team names only when not.
 */
type Data = Konventix.Competition.Data.Blocks.CompetitionParticipantsBlockData;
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

        <div class="grid gap-1">
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    :checked="props.modelValue.showMembers"
                    @change="
                        set(
                            'showMembers',
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                {{ $t('List the players of each team') }}
            </label>
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Players appear with their username only, never their real name.',
                    )
                }}
            </p>
            <InputError :message="props.errors.showMembers" />
        </div>
    </div>
</template>

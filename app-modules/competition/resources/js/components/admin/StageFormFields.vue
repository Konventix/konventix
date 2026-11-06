<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { formatLabel } from '../public/labels';
import StageSettingsFields from './StageSettingsFields.vue';

/**
 * The fields of one stage, shared by "Add another stage" and by the editor
 * of a later stage (#681): name, format, where the field comes from, how many
 * advance and the format's settings. One component, so the two forms cannot
 * drift apart. It owns no state: each form binds its own values, and `idPrefix`
 * keeps the ids of two open forms apart.
 *
 * "How many advance" is asked here but stored on the stage before
 * (`AddStage`, `UpdateStage`).
 */
const props = defineProps<{
    idPrefix: string;
    formats: string[];
    errors: Record<string, string | undefined>;
}>();

const name = defineModel<string>('name', { required: true });
const format = defineModel<string>('format', { required: true });
const entrySource = defineModel<string>('entrySource', { required: true });
const advanceCount = defineModel<number | null>('advanceCount', {
    required: true,
});
const settings = defineModel<Record<string, any> | null>('settings', {
    required: true,
});
</script>

<template>
    <div class="grid gap-3 md:grid-cols-4">
        <div class="flex flex-col gap-1">
            <Label :for="`${props.idPrefix}-name`">{{
                $t('Stage name')
            }}</Label>
            <Input :id="`${props.idPrefix}-name`" v-model="name" />
            <InputError :message="props.errors.name" />
        </div>
        <div class="flex flex-col gap-1">
            <Label :for="`${props.idPrefix}-format`">{{ $t('Format') }}</Label>
            <NativeSelect
                :id="`${props.idPrefix}-format`"
                v-model="format"
                class="h-8 px-2"
            >
                <option
                    v-for="option in props.formats"
                    :key="option"
                    :value="option"
                >
                    {{ formatLabel(option) }}
                </option>
            </NativeSelect>
            <InputError :message="props.errors.format" />
        </div>
        <div class="flex flex-col gap-1">
            <Label :for="`${props.idPrefix}-entry`">{{ $t('Field') }}</Label>
            <NativeSelect
                :id="`${props.idPrefix}-entry`"
                v-model="entrySource"
                class="h-8 px-2"
            >
                <option value="previous_stage">
                    {{ $t('Who advanced from the previous stage') }}
                </option>
                <option value="signup">
                    {{ $t('The entrants who signed up') }}
                </option>
            </NativeSelect>
            <InputError :message="props.errors.entrySource" />
        </div>
        <div class="flex flex-col gap-1">
            <Label :for="`${props.idPrefix}-advance`">{{
                $t('How many advance')
            }}</Label>
            <Input
                :id="`${props.idPrefix}-advance`"
                v-model.number="advanceCount"
                type="number"
                min="2"
            />
            <InputError :message="props.errors.advanceCount" />
        </div>
        <div class="md:col-span-4">
            <StageSettingsFields
                v-model="settings"
                :format="format"
                :errors="props.errors"
            />
        </div>
    </div>
</template>

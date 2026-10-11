<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * "Pauses tournaments: no / fully / slows them (factor)" (competition board
 * design §8.2). Only meaningful for an item with a start and an end; the
 * server refuses the flag otherwise.
 */
const flag = defineModel<string | null>('flag', { required: true });
const factor = defineModel<number | null>('factor', { required: true });

defineProps<{ flagError?: string; factorError?: string }>();
</script>

<template>
    <div class="flex flex-wrap items-end gap-3">
        <div class="flex flex-col gap-1">
            <Label for="item-competition-pause">{{
                $t('Pauses tournaments')
            }}</Label>
            <NativeSelect
                id="item-competition-pause"
                v-model="flag"
                class="h-8 px-2"
            >
                <option :value="null">{{ $t('No') }}</option>
                <option value="stop">{{ $t('Fully') }}</option>
                <option value="slow">{{ $t('Slows them') }}</option>
            </NativeSelect>
            <InputError :message="flagError" />
        </div>
        <div v-if="flag === 'slow'" class="flex flex-col gap-1">
            <Label for="item-competition-pause-factor">{{
                $t('Pace (0.05–0.95)')
            }}</Label>
            <Input
                id="item-competition-pause-factor"
                v-model.number="factor"
                type="number"
                step="0.05"
                min="0.05"
                max="0.95"
                class="w-28"
            />
            <InputError :message="factorError" />
        </div>
    </div>
</template>

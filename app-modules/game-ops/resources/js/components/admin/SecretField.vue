<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A write-only secret (design §8.3): the field starts empty whatever is
 * stored, says whether something is stored, and an empty field on save
 * keeps it (`SaveConnection`).
 */
const value = defineModel<string>({ required: true });

defineProps<{
    id: string;
    label: string;
    isSet: boolean;
    error?: string;
}>();
</script>

<template>
    <div class="grid gap-2">
        <Label :for="id">{{ label }}</Label>
        <Input
            :id="id"
            v-model="value"
            type="password"
            autocomplete="new-password"
            :placeholder="isSet ? $t('Set — leave empty to keep it') : ''"
        />
        <p class="text-xs text-text-muted">
            {{ isSet ? $t('Stored.') : $t('Not set.') }}
        </p>
        <InputError :message="error" />
    </div>
</template>

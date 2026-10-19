<script setup lang="ts">
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/**
 * A switch with three states (#533): inherit the layer above ("Default
 * (configuration: on)", "Like the operator (off)" — the caller words it),
 * on, or off. The model stays typed — null, true, false — because
 * `NativeSelect` keeps option values. Shared with the console OIDC page
 * (sub-project B).
 */
defineProps<{
    id: string;
    label: string;
    inheritLabel: string;
    disabled?: boolean;
    hint?: string;
}>();

const model = defineModel<boolean | null>({ required: true });
</script>

<template>
    <div class="grid gap-1.5">
        <Label :for="id">{{ label }}</Label>
        <NativeSelect
            :id="id"
            v-model="model"
            :disabled="disabled"
            :aria-describedby="hint ? `${id}-hint` : undefined"
        >
            <option :value="null">{{ inheritLabel }}</option>
            <option :value="true">{{ $t('On') }}</option>
            <option :value="false">{{ $t('Off') }}</option>
        </NativeSelect>
        <p v-if="hint" :id="`${id}-hint`" class="text-xs text-text-muted">
            {{ hint }}
        </p>
    </div>
</template>

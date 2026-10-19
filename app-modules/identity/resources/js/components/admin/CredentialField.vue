<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A write-only credential (#533, ADR-0058's "whether, never what"): the
 * field starts empty, a blank field keeps what is in force, the line under
 * it says where that comes from, and "Remove" — only for a value stored in
 * the console — lets the configuration apply again. Shared with the console
 * OIDC page (sub-project B).
 */
const props = defineProps<{
    id: string;
    label: string;
    secret: boolean;
    source: Konventix.Identity.Enums.ValueSource;
    error?: string;
}>();

const value = defineModel<string>({ required: true });
const clear = defineModel<boolean>('clear', { required: true });

const sourceText = computed(
    () =>
        ({
            database: trans('Set (database)'),
            environment: trans('From the configuration'),
            none: trans('Not set'),
        })[props.source],
);
</script>

<template>
    <div class="grid gap-1.5">
        <Label :for="id">{{ label }}</Label>
        <Input
            :id="id"
            v-model="value"
            :type="secret ? 'password' : 'text'"
            autocomplete="off"
            :disabled="clear"
            :aria-invalid="error ? true : undefined"
            :aria-describedby="error ? `${id}-error` : `${id}-source`"
        />
        <p
            :id="`${id}-source`"
            class="text-xs text-text-muted"
            data-test="credential-source"
        >
            {{ sourceText }}
        </p>
        <label
            v-if="source === 'database'"
            class="flex items-center gap-2 text-sm"
        >
            <Checkbox v-model="clear" />
            <span>{{ $t('Remove — the configuration applies again') }}</span>
        </label>
        <InputError :id="`${id}-error`" :message="error" />
    </div>
</template>

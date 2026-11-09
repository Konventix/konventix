<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

// local-type: one row of the label field table as the forms edit it
type FieldRule = { mode: string; default: boolean };

/**
 * The label field table (#759, D-BDG-20): for each field "always", "visitor's
 * choice" with a default, or "never". The Crew rule (D-BDG-22) is a note here:
 * crew shows its role whatever the ticket type says.
 */
const props = defineProps<{
    idPrefix: string;
    modelValue: Record<string, FieldRule>;
    keys: readonly string[];
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: Record<string, FieldRule>): void;
}>();

const names: Record<string, () => string> = {
    username: () => trans('Username'),
    name: () => trans('Name'),
    seat: () => trans('Seat'),
    ticket_type: () => trans('Ticket type'),
    social_handles: () => trans('Social handles'),
    qr: () => trans('Profile QR code'),
};

function change(key: string, patch: Partial<FieldRule>): void {
    emit('update:modelValue', {
        ...props.modelValue,
        [key]: { ...props.modelValue[key], ...patch },
    });
}
</script>

<template>
    <div class="grid gap-3" data-test="badge-field-rules">
        <div
            v-for="key in keys"
            :key="key"
            class="grid items-center gap-2 sm:grid-cols-[12rem_14rem_auto]"
        >
            <Label :for="`${idPrefix}-${key}-mode`">{{ names[key]() }}</Label>
            <NativeSelect
                :id="`${idPrefix}-${key}-mode`"
                :model-value="modelValue[key].mode"
                :data-test="`badge-rule-${key}-mode`"
                @update:model-value="change(key, { mode: String($event) })"
            >
                <option value="always">{{ $t('Always') }}</option>
                <option value="choice">{{ $t("Visitor's choice") }}</option>
                <option value="never">{{ $t('Never') }}</option>
            </NativeSelect>
            <label
                v-if="modelValue[key].mode === 'choice'"
                class="flex items-center gap-2 text-sm"
            >
                <Checkbox
                    :model-value="modelValue[key].default"
                    :data-test="`badge-rule-${key}-default`"
                    @update:model-value="
                        change(key, { default: $event === true })
                    "
                />
                {{ $t('On unless the visitor decides otherwise') }}
            </label>
        </div>
        <p class="text-sm text-text-muted">
            {{
                $t(
                    'The profile QR code needs a username: without one there is no QR code, whatever is set here. Crew labels always show the role.',
                )
            }}
        </p>
    </div>
</template>

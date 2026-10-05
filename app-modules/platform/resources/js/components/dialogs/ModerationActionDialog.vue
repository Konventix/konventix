<script setup lang="ts">
import { ref, useId, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

/**
 * A moderation decision that needs more than a click (#110): a reason the
 * affected person is shown and, for a field reset, which fields. Console copy
 * is passed in by the caller so one dialog serves block and reset.
 */
const props = defineProps<{
    open: boolean;
    title: string;
    description: string;
    confirmLabel: string;
    /** Field choices; null asks for the reason only. */
    fields: { key: string; label: string }[] | null;
    reasonRequired: boolean;
}>();

const emit = defineEmits<{
    close: [];
    confirm: [payload: { reason: string; fields: string[] }];
}>();

const reason = ref('');
const chosen = ref<string[]>([]);
const reasonId = useId();

watch(
    () => props.open,
    (open) => {
        if (open) {
            reason.value = '';
            chosen.value = [];
        }
    },
);

function toggle(key: string, checked: boolean | 'indeterminate'): void {
    chosen.value =
        checked === true
            ? [...chosen.value, key]
            : chosen.value.filter((value) => value !== key);
}

function canConfirm(): boolean {
    return (
        (!props.reasonRequired || reason.value.trim() !== '') &&
        (props.fields === null || chosen.value.length > 0)
    );
}

function confirm(): void {
    if (canConfirm()) {
        emit('confirm', { reason: reason.value.trim(), fields: chosen.value });
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => !value && emit('close')">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>
            <form
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="confirm"
            >
                <fieldset v-if="fields !== null" class="flex flex-col gap-2">
                    <legend class="mb-1 text-sm font-medium text-text">
                        {{ $t('Fields to reset') }}
                    </legend>
                    <label
                        v-for="field in fields"
                        :key="field.key"
                        class="flex items-center gap-2 text-sm text-text"
                    >
                        <Checkbox
                            :model-value="chosen.includes(field.key)"
                            @update:model-value="
                                (checked) => toggle(field.key, checked)
                            "
                        />
                        {{ field.label }}
                    </label>
                </fieldset>
                <div class="flex flex-col gap-1">
                    <Label :for="reasonId">
                        {{
                            reasonRequired
                                ? $t('Reason (shown to the person)')
                                : $t('Reason (optional, shown to the person)')
                        }}
                    </Label>
                    <Textarea
                        :id="reasonId"
                        v-model="reason"
                        maxlength="255"
                        rows="3"
                    />
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="ghost"
                        @click="emit('close')"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button type="submit" :disabled="!canConfirm()">
                        {{ confirmLabel }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

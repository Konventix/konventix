<script setup lang="ts">
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';

/**
 * The one-field dialog behind "Save this view" and "Rename" (D-RES-03): a
 * name of up to 80 characters. The page owns the request; the dialog owns the
 * text, the error wiring (`aria-invalid` + the `InputError` id, focus on the
 * refused field) and emits the name. `error` is the server's sentence for the
 * `name` field — a name already taken, too long — shown under the field.
 */
const props = defineProps<{
    title: string;
    description: string;
    submitLabel: string;
    /** The name the field opens with (the current one when renaming). */
    initialName: string;
    processing: boolean;
    error: string | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ submit: [name: string] }>();

const name = ref(props.initialName);
const field = useFormField('name', { scope: 'plan-view-name' });
const form = ref<HTMLFormElement | null>(null);

watch(open, (isOpen) => {
    if (isOpen) {
        name.value = props.initialName;
    }
});

watch(
    () => props.error,
    (message) => {
        if (message) {
            void focusFirstInvalid(form.value);
        }
    },
);

function submit(): void {
    const trimmed = name.value.trim();

    if (trimmed !== '') {
        emit('submit', trimmed);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>
            <form
                ref="form"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <div class="grid gap-2">
                    <Label :for="field.id">{{ $t('Name') }}</Label>
                    <Input
                        v-model="name"
                        v-bind="field.inputAttrs(error)"
                        maxlength="80"
                        required
                        autocomplete="off"
                    />
                    <InputError
                        :id="field.errorId"
                        :message="error ?? undefined"
                    />
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="processing || name.trim() === ''"
                    >
                        {{ submitLabel }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

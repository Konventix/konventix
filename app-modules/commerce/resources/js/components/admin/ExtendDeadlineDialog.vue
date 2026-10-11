<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { extendDeadline } from '@/routes/admin/orders';

/**
 * "Extend deadline" (#359): the operator gives a bank-transfer payer more
 * time. The new day is today or later in the brand's own calendar
 * (`brandToday`, from the server); no mail goes out. `order` is null while the
 * list's dialog is closed.
 */
const props = defineProps<{
    open: boolean;
    order: {
        id: string;
        settlementDueOn: string | null;
        brandToday: string;
    } | null;
    label?: string | null;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const form = useForm({ dueOn: '' });

const refusal = (): string | undefined =>
    (form.errors as Record<string, string>).order;

// A fresh draft each time the dialog opens for an order: the later of today
// and the current due day, so the field never starts on a refused value.
watch(
    () => [props.open, props.order?.id] as const,
    ([open]) => {
        form.clearErrors();

        if (!open || props.order === null) {
            return;
        }

        const current = props.order.settlementDueOn ?? props.order.brandToday;

        form.defaults({
            dueOn:
                current > props.order.brandToday
                    ? current
                    : props.order.brandToday,
        });
        form.reset();
    },
    { immediate: true },
);

useUnsavedChanges(() => props.open && form.isDirty);

function submit(): void {
    if (props.order === null) {
        return;
    }

    form.post(extendDeadline(props.order.id).url, {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
    });
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Extend deadline') }}</DialogTitle>
                <DialogDescription>
                    <span class="font-medium">{{ label ?? order?.id }}</span
                    >.
                    {{
                        $t(
                            'Choose the new due day for the transfer. The payer is not notified; send a reminder if you want them to know.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <InputError :message="refusal()" />

                <div class="grid gap-2">
                    <Label for="extend-due-on">{{ $t('New due day') }}</Label>
                    <Input
                        id="extend-due-on"
                        v-model="form.dueOn"
                        type="date"
                        :min="order?.brandToday"
                        :aria-invalid="form.errors.dueOn ? true : undefined"
                        :aria-describedby="
                            form.errors.dueOn
                                ? 'extend-due-on-error'
                                : undefined
                        "
                    />
                    <InputError
                        id="extend-due-on-error"
                        :message="form.errors.dueOn"
                    />
                </div>

                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="emit('update:open', false)"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Extend deadline') }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>

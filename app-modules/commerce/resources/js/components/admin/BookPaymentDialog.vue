<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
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
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatMoney } from '@/lib/money';
import { bookPayment } from '@/routes/admin/orders';
import { paymentMethodLabels } from '../../lib/labels';
import type { PaymentMethod } from '../../lib/labels';

/**
 * The console's booking form (#359): an operator records money that reached
 * the organizer outside the platform — a transfer, cash, the card terminal.
 * Used by the orders list (row action) and the order page, which both pass
 * the order they mean; `order` is null while the list's dialog is closed.
 *
 * The amount is prefilled with the order's gross and must stay equal to it
 * until partial payments exist (#35); the server says so under `amount`
 * when it does not. The received day defaults to today in the brand's own
 * calendar (`brandToday`, from the server) and cannot be in the future.
 * Refusals that belong to no field (wrong status, a sale settled elsewhere)
 * arrive under `order`.
 *
 * A cancelled order takes the money but stays cancelled (ADR-0057 point 9):
 * the dialog says so before the operator presses the button.
 */
const props = defineProps<{
    open: boolean;
    order: {
        id: string;
        status: string;
        currency: string;
        totalGross: string;
        brandToday: string;
    } | null;
    /** What the dialog's description calls the order: invoice number or id. */
    label?: string | null;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const methods = Object.entries(paymentMethodLabels()).map(([value, label]) => ({
    value: value as PaymentMethod,
    label,
}));

const form = useForm<{
    method: PaymentMethod;
    amount: string;
    receivedOn: string;
    reference: string | null;
    note: string | null;
}>({
    method: 'bank_transfer',
    amount: '',
    receivedOn: '',
    reference: null,
    note: null,
});

const cancelled = computed(
    () =>
        props.order?.status === 'cancelled' ||
        props.order?.status === 'abandoned',
);

/** Errors that belong to no field of this form. */
const refusal = computed(() => (form.errors as Record<string, string>).order);

// A fresh draft each time the dialog opens for an order: the amount and the
// day are the order's, not whatever the previous order left in the form.
watch(
    () => [props.open, props.order?.id] as const,
    ([open]) => {
        form.clearErrors();

        if (!open || props.order === null) {
            return;
        }

        form.defaults({
            method: 'bank_transfer',
            amount: props.order.totalGross,
            receivedOn: props.order.brandToday,
            reference: null,
            note: null,
        });
        form.reset();
    },
    { immediate: true },
);

// Only while the dialog is open (ADR-0038).
useUnsavedChanges(() => props.open && form.isDirty);

function submit(): void {
    if (props.order === null) {
        return;
    }

    form
        // Emptied text fields post `''`; the stored value is words or nothing.
        .transform((data) => ({
            ...data,
            reference: data.reference || null,
            note: data.note || null,
        }))
        .post(bookPayment(props.order.id).url, {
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
                <DialogTitle>{{
                    cancelled
                        ? $t('Record received payment')
                        : $t('Book payment')
                }}</DialogTitle>
                <DialogDescription>
                    <span class="font-medium">{{ label ?? order?.id }}</span>
                    ({{
                        order
                            ? formatMoney(order.totalGross, order.currency)
                            : ''
                    }}).
                    {{
                        cancelled
                            ? $t(
                                  'This order was cancelled. The money is recorded as unapplied payment and the order stays cancelled; you decide about it afterwards.',
                              )
                            : $t(
                                  'Record the money you received. The order is marked as paid and its registrations are confirmed.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <InputError :message="refusal" />

                <div class="grid gap-2">
                    <Label for="book-method">{{ $t('Payment method') }}</Label>
                    <NativeSelect
                        id="book-method"
                        v-model="form.method"
                        :aria-invalid="form.errors.method ? true : undefined"
                        :aria-describedby="
                            form.errors.method ? 'book-method-error' : undefined
                        "
                    >
                        <option
                            v-for="method in methods"
                            :key="method.value"
                            :value="method.value"
                        >
                            {{ method.label }}
                        </option>
                    </NativeSelect>
                    <InputError
                        id="book-method-error"
                        :message="form.errors.method"
                    />
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div class="grid gap-2">
                        <Label for="book-amount">
                            {{ $t('Amount') }} ({{ order?.currency }})
                        </Label>
                        <Input
                            id="book-amount"
                            v-model="form.amount"
                            inputmode="decimal"
                            :aria-invalid="
                                form.errors.amount ? true : undefined
                            "
                            :aria-describedby="
                                form.errors.amount
                                    ? 'book-amount-error'
                                    : undefined
                            "
                        />
                        <InputError
                            id="book-amount-error"
                            :message="form.errors.amount"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="book-received-on">{{
                            $t('Received on')
                        }}</Label>
                        <Input
                            id="book-received-on"
                            v-model="form.receivedOn"
                            type="date"
                            :max="order?.brandToday"
                            :aria-invalid="
                                form.errors.receivedOn ? true : undefined
                            "
                            :aria-describedby="
                                form.errors.receivedOn
                                    ? 'book-received-on-error'
                                    : undefined
                            "
                        />
                        <InputError
                            id="book-received-on-error"
                            :message="form.errors.receivedOn"
                        />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label for="book-reference">{{
                        $t('Reference (optional)')
                    }}</Label>
                    <Input
                        id="book-reference"
                        v-model="form.reference"
                        maxlength="140"
                        :aria-invalid="form.errors.reference ? true : undefined"
                        :aria-describedby="
                            form.errors.reference
                                ? 'book-reference-error'
                                : undefined
                        "
                    />
                    <InputError
                        id="book-reference-error"
                        :message="form.errors.reference"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="book-note">{{ $t('Note (optional)') }}</Label>
                    <textarea
                        id="book-note"
                        v-model="form.note"
                        rows="3"
                        class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                        :aria-invalid="form.errors.note ? true : undefined"
                        :aria-describedby="
                            form.errors.note ? 'book-note-error' : undefined
                        "
                    />
                    <InputError
                        id="book-note-error"
                        :message="form.errors.note"
                    />
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        :disabled="form.processing"
                        @click="emit('update:open', false)"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button type="submit" :disabled="form.processing">
                        {{
                            cancelled
                                ? $t('Record payment')
                                : $t('Book payment')
                        }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>

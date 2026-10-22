<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useId, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { focusFirstInvalid } from '@/composables/useFormField';
import { swap } from '@/routes/admin/seating/claims';
import { seatedTickets } from './rowTickets';

/**
 * The organiser swaps the seats of two holders of one row ticket (ADR-0090,
 * design §7.4, D-RES-12: swaps stay the organiser's). Two selects of the
 * tickets that sit in the row; `SwapRowSeats` trades their places in one
 * transaction. A holder moving to a free place of the row is the pick, not
 * this.
 */
type RowTicket = Konventix.Resources.Data.RowTicketData;
type Seat = Konventix.Resources.Data.RowTicketSeatData;

const props = defineProps<{
    ticket: RowTicket | null;
    title: string;
}>();
const open = defineModel<boolean>('open', { default: false });

const formRoot = ref<HTMLFormElement | null>(null);
const firstId = useId();
const secondId = useId();
const form = useForm<{ firstAdmissionId: string; secondAdmissionId: string }>({
    firstAdmissionId: '',
    secondAdmissionId: '',
});

const seats = computed<Seat[]>(() =>
    props.ticket ? seatedTickets(props.ticket) : [],
);

const error = computed(
    () =>
        (form.errors as Record<string, string | undefined>).admissionIds ??
        form.errors.firstAdmissionId ??
        form.errors.secondAdmissionId,
);

function optionLabel(seat: Seat): string {
    return [
        trans('Ticket :number', { number: String(seat.number) }),
        seat.holderName ?? trans('Not handed out'),
        seat.placeRef ?? '',
    ]
        .filter(Boolean)
        .join(' · ');
}

watch(open, (isOpen) => {
    if (isOpen) {
        form.reset();
        form.clearErrors();
    }
});

function submit(): void {
    if (!props.ticket) {
        return;
    }

    form.post(swap(props.ticket.claimId).url, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
        onError: () => void focusFirstInvalid(formRoot.value ?? undefined),
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>{{ $t('Swap two seats') }}</DialogTitle>
                <DialogDescription>{{ props.title }}</DialogDescription>
            </DialogHeader>

            <form
                ref="formRoot"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <div class="flex flex-col gap-1.5">
                    <Label :for="firstId">{{ $t('First ticket') }}</Label>
                    <NativeSelect
                        :id="firstId"
                        v-model="form.firstAdmissionId"
                        :aria-invalid="error ? 'true' : undefined"
                    >
                        <option value="">{{ $t('Choose a ticket') }}</option>
                        <option
                            v-for="seat in seats"
                            :key="seat.admissionId"
                            :value="seat.admissionId"
                        >
                            {{ optionLabel(seat) }}
                        </option>
                    </NativeSelect>
                </div>
                <div class="flex flex-col gap-1.5">
                    <Label :for="secondId">{{ $t('Second ticket') }}</Label>
                    <NativeSelect
                        :id="secondId"
                        v-model="form.secondAdmissionId"
                        :aria-invalid="error ? 'true' : undefined"
                    >
                        <option value="">{{ $t('Choose a ticket') }}</option>
                        <option
                            v-for="seat in seats"
                            :key="seat.admissionId"
                            :value="seat.admissionId"
                            :disabled="
                                seat.admissionId === form.firstAdmissionId
                            "
                        >
                            {{ optionLabel(seat) }}
                        </option>
                    </NativeSelect>
                </div>
                <InputError :message="error" />

                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="
                            form.processing ||
                            form.firstAdmissionId === '' ||
                            form.secondAdmissionId === '' ||
                            form.firstAdmissionId === form.secondAdmissionId
                        "
                    >
                        {{ $t('Swap seats') }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>

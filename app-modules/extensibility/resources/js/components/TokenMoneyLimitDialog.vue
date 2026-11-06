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
import { formatMoney } from '@/lib/money';
import { moneyLimit as moneyLimitRoute } from '@/routes/admin/api-tokens';

type Row = Konventix.Extensibility.Data.ApiTokenRowData;

/** #743: a person sets what a token may move in money per 24 hours. */
const props = defineProps<{ row: Row | null }>();
const emit = defineEmits<{ close: [] }>();

const limitForm = useForm<{ moneyLimit: string }>({ moneyLimit: '0' });

watch(
    () => props.row,
    (row) => {
        limitForm.clearErrors();
        limitForm.moneyLimit = row?.moneyLimit ?? '0';
    },
);

function saveLimit(): void {
    if (props.row === null) {
        return;
    }

    limitForm.put(moneyLimitRoute({ token: props.row.id }).url, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Dialog
        :open="row !== null"
        @update:open="(open: boolean) => !open && emit('close')"
    >
        <DialogContent v-if="row">
            <DialogHeader>
                <DialogTitle>
                    {{
                        $t('Money limit of :token', {
                            token: row.name,
                        })
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Used in the last 24 hours: :used. Only a person can change this; a token never can.',
                            {
                                used: formatMoney(row.moneyUsed, 'EUR'),
                            },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-2">
                <Label for="limit-amount">{{
                    $t('Money limit per 24 hours (EUR)')
                }}</Label>
                <Input
                    id="limit-amount"
                    v-model="limitForm.moneyLimit"
                    inputmode="decimal"
                    class="w-44"
                />
                <InputError :message="limitForm.errors.moneyLimit" />
            </div>
            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    :disabled="limitForm.processing"
                    @click="emit('close')"
                >
                    {{ $t('Cancel') }}
                </Button>
                <Button
                    type="button"
                    :disabled="limitForm.processing"
                    @click="saveLimit"
                >
                    {{ $t('Save changes') }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>

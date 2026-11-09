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
import {
    moneyLimit as moneyLimitRoute,
    resolveMovement,
} from '@/routes/admin/api-tokens';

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

const resolveForm = useForm<{ outcome: 'paid' | 'not_paid' }>({
    outcome: 'not_paid',
});

/** #749: after a look at the provider's dashboard, a person settles a movement nobody could. */
function resolve(movementId: string, outcome: 'paid' | 'not_paid'): void {
    if (props.row === null) {
        return;
    }

    resolveForm.outcome = outcome;
    resolveForm.post(
        resolveMovement({ token: props.row.id, movement: movementId }).url,
        { preserveScroll: true },
    );
}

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
            <div
                v-if="row.unclearMovements.length > 0"
                class="grid gap-2 rounded-surfaces-panel edge-surfaces border-border bg-subtle p-3"
                data-test="unclear-movements"
            >
                <p class="text-sm font-medium">
                    {{ $t('Movements with an unknown outcome') }}
                </p>
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            "The provider did not answer, so nobody knows whether the money moved. Look at the provider's dashboard first, then say what you found. Until then this token cannot touch the order, and the amount counts against its limit.",
                        )
                    }}
                </p>
                <div
                    v-for="movement in row.unclearMovements"
                    :key="movement.id"
                    class="flex flex-wrap items-center justify-between gap-2"
                    data-test="unclear-movement"
                >
                    <span class="text-sm">
                        {{ movement.action }} · {{ movement.subjectKind }}
                        {{ movement.subjectRef }} ·
                        {{ formatMoney(movement.amount, movement.currency) }}
                    </span>
                    <span class="flex gap-2">
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            :disabled="resolveForm.processing"
                            @click="resolve(movement.id, 'not_paid')"
                        >
                            {{ $t('Nothing was paid') }}
                        </Button>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            :disabled="resolveForm.processing"
                            @click="resolve(movement.id, 'paid')"
                        >
                            {{ $t('It was paid') }}
                        </Button>
                    </span>
                </div>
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

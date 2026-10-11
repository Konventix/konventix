<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { cancelReversed, returnStock } from '@/routes/admin/orders';

/**
 * The two console forms that decide about product stock of a PAID order
 * (#190), which is never released by itself because the goods may already be
 * handed out:
 *
 * - `cancel`: the manual "cancel reversed order" dialog, with the same
 *   per-product-line "not handed out yet, back to stock" checkboxes the refund
 *   dialog offers;
 * - `return`: the order page's "Return to stock" for a cancelled or refunded
 *   order whose note says stock was not released. Besides the lines it can say
 *   the rest was handed out, which clears the note.
 *
 * Unticked is the default; nothing goes back unless the operator says so. The
 * server refuses a stale pick and the message lands under `order`, shown at
 * the top of the form.
 */
type StockLine = Konventix.Commerce.Data.OrderCreditLineData;

const props = defineProps<{
    open: boolean;
    mode: 'cancel' | 'return';
    orderId: string;
    lines: StockLine[];
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const form = useForm<{
    stockReleases: { orderLineId: string; quantity: number }[];
    handedOut: boolean;
}>({ stockReleases: [], handedOut: false });

const backToStock = ref<Record<string, boolean>>({});

const stockLines = computed(() =>
    props.lines.filter((line) => line.stockReleasable > 0),
);

const selection = computed(() =>
    stockLines.value
        .filter((line) => backToStock.value[line.id] === true)
        .map((line) => ({
            orderLineId: line.id,
            quantity: line.stockReleasable,
        })),
);

const refusal = computed(() => (form.errors as Record<string, string>).order);

const nothingToDo = computed(
    () =>
        props.mode === 'return' &&
        selection.value.length === 0 &&
        !form.handedOut,
);

watch(
    () => props.open,
    (open) => {
        if (open) {
            return;
        }

        form.reset();
        form.clearErrors();
        backToStock.value = {};
    },
);

function submit(): void {
    const url =
        props.mode === 'cancel'
            ? cancelReversed(props.orderId).url
            : returnStock(props.orderId).url;

    form.transform((data) => ({
        ...data,
        stockReleases: selection.value,
    })).post(url, {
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
                    mode === 'cancel'
                        ? $t('Cancel this order?')
                        : $t('Return to stock')
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        mode === 'cancel'
                            ? $t(
                                  'Where an invoice exists it will be credited, and the reversed payment will no longer be chased.',
                              )
                            : $t(
                                  'Tick the product lines that were never handed out to put them back into stock.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <InputError :message="refusal" />

                <fieldset v-if="stockLines.length > 0" class="grid gap-2">
                    <legend class="text-sm font-medium">
                        {{ $t('Stock') }}
                    </legend>
                    <p class="text-sm text-text-muted">
                        {{
                            $t(
                                'Stock is not released by itself, because the goods may already be handed out. Tick the product lines that were not handed out yet to put them back into stock.',
                            )
                        }}
                    </p>
                    <div
                        v-for="line in stockLines"
                        :key="line.id"
                        class="flex items-center gap-3"
                    >
                        <Checkbox
                            :id="`order-stock-${line.id}`"
                            :model-value="backToStock[line.id] === true"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    (backToStock = {
                                        ...backToStock,
                                        [line.id]: value === true,
                                    })
                            "
                        />
                        <Label :for="`order-stock-${line.id}`">
                            {{
                                $t(
                                    ':item (:count): not handed out yet, back to stock',
                                    {
                                        item: line.label,
                                        count: String(line.stockReleasable),
                                    },
                                )
                            }}
                        </Label>
                    </div>
                </fieldset>

                <div v-if="mode === 'return'" class="flex items-center gap-3">
                    <Checkbox
                        id="order-stock-handed-out"
                        :model-value="form.handedOut"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (form.handedOut = value === true)
                        "
                    />
                    <Label for="order-stock-handed-out">{{
                        $t('The rest was handed out; remove the stock note')
                    }}</Label>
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
                    <Button
                        type="submit"
                        :variant="mode === 'cancel' ? 'destructive' : 'default'"
                        :disabled="form.processing || nothingToDo"
                    >
                        {{
                            mode === 'cancel'
                                ? $t('Cancel order')
                                : $t('Return to stock')
                        }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>

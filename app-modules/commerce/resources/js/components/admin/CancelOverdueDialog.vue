<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import PersonName from '@/components/PersonName.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatMoney } from '@/lib/money';
import { cancelOverdue, overdueBankTransfers } from '@/routes/admin/orders';

/**
 * "Cancel all overdue bank transfers" (#359). Opening the dialog reads the
 * orders the run would cancel — the same selection the Action uses — and
 * lists them (reference, buyer, amount, days overdue); only the confirmation
 * cancels. The result, one line per order that was skipped, replaces the list
 * once the run has finished. Nothing here runs by itself.
 */
type PreviewOrder = Konventix.Commerce.Data.OverdueOrderPreviewData;

type Outcome = Konventix.Commerce.Data.BulkCancelOutcomeData;

const props = defineProps<{ open: boolean }>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const status = ref<'loading' | 'ready' | 'error'>('loading');
const orders = ref<PreviewOrder[]>([]);
const outcome = ref<Outcome | null>(null);
const processing = ref(false);

async function loadPreview(): Promise<void> {
    status.value = 'loading';
    orders.value = [];
    outcome.value = null;

    try {
        const response = await fetch(overdueBankTransfers().url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            status.value = 'error';

            return;
        }

        orders.value = (await response.json()).orders as PreviewOrder[];
        status.value = 'ready';
    } catch {
        status.value = 'error';
    }
}

watch(
    () => props.open,
    (open) => {
        if (open) {
            void loadPreview();
        }
    },
    { immediate: true },
);

// The Action's result arrives as flashed data on the redirect back.
let stopListening: (() => void) | undefined;

onMounted(() => {
    stopListening = router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;

        if (flash?.bulkCancel) {
            outcome.value = flash.bulkCancel as Outcome;
        }
    });
});

onBeforeUnmount(() => stopListening?.());

function confirm(): void {
    processing.value = true;

    router.post(
        cancelOverdue().url,
        { orderIds: orders.value.map((order) => order.id) },
        {
            preserveScroll: true,
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent class="sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>{{
                    $t('Cancel all overdue bank transfers')
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        outcome
                            ? $t(
                                  ':cancelled orders cancelled, :skipped skipped.',
                                  {
                                      cancelled: String(outcome.cancelled),
                                      skipped: String(outcome.skipped),
                                  },
                              )
                            : $t(
                                  'These orders are cancelled one by one: reserved coupon uses are given back, and where an invoice exists it will be credited. The payers are not asked first.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>

            <p v-if="status === 'loading'" class="text-sm text-text-muted">
                {{ $t('Loading…') }}
            </p>
            <p v-else-if="status === 'error'" class="text-sm text-danger">
                {{ $t('The orders could not be loaded.') }}
            </p>

            <template v-else-if="outcome">
                <p v-if="outcome.items.length === 0" class="text-sm">
                    {{ $t('No bank transfer is overdue.') }}
                </p>
                <ul
                    v-else
                    class="flex max-h-72 flex-col gap-1 overflow-y-auto text-sm"
                >
                    <li v-for="item in outcome.items" :key="item.orderId">
                        <span class="font-mono">{{ item.reference }}</span>
                        <span v-if="item.cancelled"
                            >: {{ $t('Order cancelled.') }}</span
                        >
                        <span v-else class="text-danger">
                            : {{ $t('skipped') }} ({{ item.reason }})
                        </span>
                    </li>
                </ul>
                <div class="flex justify-end">
                    <Button @click="emit('update:open', false)">
                        {{ $t('Close') }}
                    </Button>
                </div>
            </template>

            <template v-else>
                <p v-if="orders.length === 0" class="text-sm">
                    {{ $t('No bank transfer is overdue.') }}
                </p>
                <div v-else class="max-h-72 overflow-y-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{{
                                    $t('Order reference')
                                }}</TableHead>
                                <TableHead>{{ $t('Buyer') }}</TableHead>
                                <TableHead class="text-right">{{
                                    $t('Amount')
                                }}</TableHead>
                                <TableHead class="text-right">{{
                                    $t('Days overdue')
                                }}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow v-for="order in orders" :key="order.id">
                                <TableCell class="font-mono">{{
                                    order.reference
                                }}</TableCell>
                                <TableCell>
                                    <PersonName
                                        :name="order.payerName"
                                        :username="order.payerUsername"
                                        fallback="—"
                                    />
                                </TableCell>
                                <TableCell class="text-right">
                                    {{
                                        formatMoney(
                                            order.totalGross,
                                            order.currency,
                                        )
                                    }}
                                </TableCell>
                                <TableCell class="text-right">{{
                                    order.daysOverdue
                                }}</TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
                <div class="flex justify-end gap-2">
                    <Button
                        variant="outline"
                        @click="emit('update:open', false)"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        variant="destructive"
                        :disabled="
                            status !== 'ready' ||
                            orders.length === 0 ||
                            processing
                        "
                        @click="confirm"
                    >
                        {{
                            $t('Cancel :count orders', {
                                count: String(orders.length),
                            })
                        }}
                    </Button>
                </div>
            </template>
        </DialogContent>
    </Dialog>
</template>

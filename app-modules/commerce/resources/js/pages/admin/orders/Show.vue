<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { AlertCircle, Landmark, Undo2, XCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatDateTime } from '@/lib/datetime';
import { billingAddress, cancelUnpaid, remind } from '@/routes/admin/orders';
import BookPaymentDialog from '../../../components/admin/BookPaymentDialog.vue';
import ExtendDeadlineDialog from '../../../components/admin/ExtendDeadlineDialog.vue';
import OrderBillingAddressCard from '../../../components/admin/OrderBillingAddressCard.vue';
import OrderCreditNotesCard from '../../../components/admin/OrderCreditNotesCard.vue';
import OrderInvoiceCard from '../../../components/admin/OrderInvoiceCard.vue';
import OrderLinesCard from '../../../components/admin/OrderLinesCard.vue';
import OrderPaymentsCard from '../../../components/admin/OrderPaymentsCard.vue';
import OrderRefundDialog from '../../../components/admin/OrderRefundDialog.vue';
import OrderReversalsCard from '../../../components/admin/OrderReversalsCard.vue';
import OrderStockDialog from '../../../components/admin/OrderStockDialog.vue';
import OrderUnappliedAlert from '../../../components/admin/OrderUnappliedAlert.vue';
import {
    legacySourceLabel,
    orderStatusLabel,
    settlesTypeLabel,
} from '../../../lib/labels';
import type { OrderReversal, UnappliedPayment } from './reversals';
import { canBookPayment, repaymentDeadline } from './reversals';

/**
 * One order end to end: lines, invoice with billing party, payment
 * attempts (webhooks are the settlement truth — ADR-0039) and credit
 * notes. Booking a bank transfer by hand lives here as well as on the
 * index (separate capability, ADR-0013).
 */
const props = defineProps<{
    /** `commerce.view-invoices`: the PDF downloads answer 403 without it. */
    canDownloadDocuments: boolean;
    /** #442: a pending transfer/door order the user may give up. */
    canCancelUnpaid: boolean;
    /** #359: a reminder could go out now (bank transfer, none sent today). */
    canRemind: boolean;
    canExtendDeadline: boolean;
    /**
     * The seven reads behind the page are `OrderDetailReader`'s (#744), the
     * generated `CommerceOrderDetailData` blocks: the token API answers the same.
     */
    order: Konventix.Commerce.Data.CommerceOrderDetailOrderData;
    /**
     * Each line with what is left of it to credit (#7, D-0.8.2-1). The
     * refund dialog's picker reads `remainingQuantity` off it.
     */
    lines: Konventix.Commerce.Data.OrderCreditLineData[];
    invoice: Konventix.Commerce.Data.CommerceOrderInvoiceData | null;
    payments: Konventix.Commerce.Data.CommerceOrderPaymentData[];
    creditNotes: Konventix.Commerce.Data.CommerceOrderCreditNoteData[];
    /** ADR-0057 point 8 — every row the order has, withdrawn ones included. */
    reversals: OrderReversal[];
    /** ADR-0057 point 9 / #6 — money the order could not take. */
    unappliedPayment: UnappliedPayment | null;
}>();

function statusVariant(
    status: string,
): 'default' | 'secondary' | 'destructive' {
    if (status === 'paid') {
        return 'default';
    }

    return status === 'cancelled' || status === 'payment_reversed'
        ? 'destructive'
        : 'secondary';
}

/** The wording and the deadline rule are shared with the index list. */
const deadline = computed<string | null>(() =>
    repaymentDeadline(props.reversals),
);

const bookOpen = ref(false);

/**
 * #4: the retrofit for an order the small-amount threshold caught with no
 * address (`IssueInvoiceOnOrderPaid`'s own docblock) — shown only where it
 * could possibly apply, and never once an invoice already exists, since an
 * issued one is frozen for good (ADR-0031). Pre-filled from whatever the
 * order's own party already carries (name and email survive from the
 * account, ADR-0048), so this reads as completing the party, not starting
 * one from nothing. Never on a sale settled outside this instance (#295):
 * no invoice may be issued for it, so there is no address to complete.
 */
const showBillingAddressForm = computed(
    () =>
        props.order.legacy === null &&
        props.order.billingAddressRequired &&
        !props.order.billingParty?.hasPostalAddress &&
        props.invoice === null,
);

const billingAddressForm = useForm({
    organizationName: props.order.billingParty?.organizationName ?? null,
    recipientName: props.order.billingParty?.recipientName ?? null,
    addressLine: props.order.billingParty?.addressLine ?? null,
    postalCode: props.order.billingParty?.postalCode ?? null,
    city: props.order.billingParty?.city ?? null,
    countryCode: props.order.billingParty?.countryCode ?? 'DE',
    vatId: props.order.billingParty?.vatId ?? null,
});

useUnsavedChanges(
    () => showBillingAddressForm.value && billingAddressForm.isDirty,
);

function submitBillingAddress(): void {
    billingAddressForm.post(billingAddress(props.order.id).url, {
        preserveScroll: true,
    });
}

const ask = useConfirm();

const extendOpen = ref(false);

/** #359: a refusal (already reminded today, no address) arrives as a form error. */
function sendReminder(): void {
    router.post(
        remind(props.order.id).url,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                toast.error(Object.values(errors)[0] ?? '');
            },
        },
    );
}

/**
 * ADR-0057 point 4: the operator's manual "cancel now" for a reversed order
 * whose payment never came back — the deadline sweep does the same thing
 * automatically, this button lets the operator do it earlier. A credit note
 * corrects the invoice where one exists; the confirmation follows the same
 * themed `useConfirm()` dialog the products page uses for its own
 * destructive action (`products/Edit.vue`).
 */
const stockDialog = ref<'cancel' | 'return' | null>(null);

/**
 * #190: a cancelled or refunded paid order that still carries the "stock not
 * released" note can have its product lines put back later.
 */
const canReturnStock = computed(
    () =>
        props.order.legacy === null &&
        props.order.stockNote !== null &&
        (props.order.status === 'cancelled' ||
            props.order.status === 'refunded'),
);

async function submitCancelUnpaid(): Promise<void> {
    if (
        !(await ask({
            title: trans('Cancel this unpaid order?'),
            body: trans(
                'Reserved coupon uses are given back, and where an invoice exists it will be credited. A confirmed registration stays and can be paid again with Pay now; one that is not yet confirmed is cancelled.',
            ),
            confirmLabel: trans('Cancel unpaid order'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(cancelUnpaid(props.order.id).url, {}, { preserveScroll: true });
}

/**
 * Two orders can be refunded (#6, ADR-0057 point 9): a paid one, and a
 * cancelled one still holding money nobody could apply — the PSP success
 * that landed after a sweep had already called the order off. The second is
 * `RefundOrder`'s provider leg without a credit note: the money goes back
 * through the account it came from, the order stays cancelled, and no
 * document is written, because a cancelled order has none to correct.
 *
 * The form itself — the reason, the note and D-0.8.2-1's line-and-quantity
 * picker — is `OrderRefundDialog.vue`. It owns its own `useForm`, so
 * nothing of it is left on this page but the button that opens it.
 */
const canRefund = computed(
    () =>
        props.order.legacy === null &&
        (props.order.status === 'paid' || props.unappliedPayment !== null),
);

const refundOpen = ref(false);
</script>

<template>
    <Head :title="$t('Order :id', { id: order.id })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="
                $t('Order · :type :id', {
                    type: settlesTypeLabel(order.settlesType),
                    id: order.settlesId,
                })
            "
            :description="
                $t(':brand — created :time', {
                    brand: order.brand,
                    time: formatDateTime(order.createdAt) || $t('unknown'),
                })
            "
        >
            <Badge :variant="statusVariant(order.status)">{{
                orderStatusLabel(order.status)
            }}</Badge>
            <Badge v-if="order.legacy" variant="secondary">{{
                $t('Legacy · :source', {
                    source: legacySourceLabel(order.legacy.source),
                })
            }}</Badge>
            <span
                v-if="order.status === 'payment_reversed' && deadline"
                class="text-sm text-text-muted"
            >
                {{ $t('— owed again until :date', { date: deadline }) }}
            </span>
            <Button
                v-if="!order.legacy && canBookPayment(order.status)"
                variant="outline"
                @click="bookOpen = true"
            >
                <Landmark class="size-4" />
                {{
                    order.status === 'cancelled' || order.status === 'abandoned'
                        ? $t('Record received payment')
                        : $t('Book payment')
                }}
            </Button>
            <Button
                v-if="canRefund"
                variant="outline"
                @click="refundOpen = true"
            >
                <Undo2 class="size-4 text-danger" />
                {{
                    unappliedPayment
                        ? $t('Refund unapplied payment')
                        : $t('Refund order')
                }}
            </Button>
            <Button
                v-if="canReturnStock"
                variant="outline"
                @click="stockDialog = 'return'"
            >
                {{ $t('Return to stock') }}
            </Button>
            <Button v-if="canRemind" variant="outline" @click="sendReminder">
                {{ $t('Send reminder') }}
            </Button>
            <Button
                v-if="canExtendDeadline"
                variant="outline"
                @click="extendOpen = true"
            >
                {{ $t('Extend deadline') }}
            </Button>
            <Button
                v-if="canCancelUnpaid"
                variant="ghost"
                @click="submitCancelUnpaid"
            >
                <XCircle class="size-4 text-danger" />
                {{ $t('Cancel unpaid order') }}
            </Button>
            <Button
                v-if="!order.legacy && order.status === 'payment_reversed'"
                variant="ghost"
                @click="stockDialog = 'cancel'"
            >
                <XCircle class="size-4 text-danger" />
                {{ $t('Cancel order') }}
            </Button>
        </AdminPageHeader>

        <Alert v-if="order.stockNote">
            <AlertCircle class="size-4" />
            <AlertTitle>{{ $t('Stock') }}</AlertTitle>
            <AlertDescription>{{ order.stockNote }}</AlertDescription>
        </Alert>

        <p v-if="order.remindedAt" class="text-sm text-text-muted">
            {{
                $t('Last reminder sent: :date', {
                    date: formatDateTime(order.remindedAt),
                })
            }}
        </p>

        <!-- #295: the three actions above are withheld, and the actions
             refuse on the server too; this says why. -->
        <p v-if="order.legacy" class="text-sm text-text-muted">
            {{
                order.legacy.reference
                    ? $t(
                          'Settled outside Konventix (:source, :reference); no invoice, refund or payment can be booked here.',
                          {
                              source: legacySourceLabel(order.legacy.source),
                              reference: order.legacy.reference,
                          },
                      )
                    : $t(
                          'Settled outside Konventix (:source); no invoice, refund or payment can be booked here.',
                          { source: legacySourceLabel(order.legacy.source) },
                      )
            }}
        </p>

        <!-- #73/#7: the money goes back for the whole order or for the
             lines the operator picked, and the places a *whole* refund paid
             for are released with it — a direct registration order through
             `OrderRefunded`, a cart order's registration lines through
             `OrderLineCancelled`. A partial one releases nothing and leaves
             the order `paid`. -->
        <BookPaymentDialog
            v-model:open="bookOpen"
            :order="order"
            :label="invoice?.number"
        />

        <ExtendDeadlineDialog
            v-model:open="extendOpen"
            :order="order"
            :label="invoice?.number"
        />

        <OrderStockDialog
            :open="stockDialog !== null"
            :mode="stockDialog ?? 'return'"
            :order-id="order.id"
            :lines="lines"
            @update:open="
                (value: boolean) => (stockDialog = value ? stockDialog : null)
            "
        />

        <OrderRefundDialog
            v-model:open="refundOpen"
            :order="order"
            :lines="lines"
            :unapplied="unappliedPayment !== null"
            :creditable="invoice !== null"
        />

        <OrderUnappliedAlert
            v-if="unappliedPayment"
            :unapplied="unappliedPayment"
        />

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
            <OrderLinesCard :order="order" :lines="lines" />

            <div class="flex min-w-0 flex-col gap-6">
                <OrderInvoiceCard
                    :order="order"
                    :invoice="invoice"
                    :can-download-documents="canDownloadDocuments"
                />

                <!--
                    #4: above the 250 € small-amount ceiling (§33 UStDV),
                    §14 Abs. 4 UStG needs the recipient's postal address on
                    the invoice — IssueInvoiceOnOrderPaid withholds the
                    Rechnung rather than issue one missing it. This is the
                    operator's retrofit: complete the party, and for an
                    already-paid order the invoice is issued the moment
                    this form is saved.
                -->
                <OrderBillingAddressCard
                    v-if="order.legacy === null && order.billingAddressRequired"
                    :order="order"
                    :billing-form="billingAddressForm"
                    :show-form="showBillingAddressForm"
                    @submit="submitBillingAddress"
                />

                <OrderCreditNotesCard
                    v-if="creditNotes.length"
                    :order="order"
                    :credit-notes="creditNotes"
                    :can-download-documents="canDownloadDocuments"
                />
            </div>
        </div>

        <OrderPaymentsCard :payments="payments" />

        <OrderReversalsCard v-if="reversals.length" :reversals="reversals" />
    </div>
</template>

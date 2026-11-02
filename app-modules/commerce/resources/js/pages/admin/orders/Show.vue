<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { AlertCircle, FileText, Landmark, Undo2, XCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCaption,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { document as creditNoteDocument } from '@/routes/admin/credit-notes';
import { document as invoiceDocument } from '@/routes/admin/invoices';
import { billingAddress, cancelUnpaid, remind } from '@/routes/admin/orders';
import BookPaymentDialog from '../../../components/admin/BookPaymentDialog.vue';
import ExtendDeadlineDialog from '../../../components/admin/ExtendDeadlineDialog.vue';
import OrderRefundDialog from '../../../components/admin/OrderRefundDialog.vue';
import OrderStockDialog from '../../../components/admin/OrderStockDialog.vue';
import {
    legacySourceLabel,
    orderStatusLabel,
    paymentStatusLabel,
    refundReasonLabel,
    reversalStatusLabel,
    settlesTypeLabel,
    taxTreatmentLabel,
} from '../../../lib/labels';
import type { OrderReversal, UnappliedPayment } from './reversals';
import {
    canBookPayment,
    repaymentDeadline,
    reversalKindLabel,
} from './reversals';

/**
 * One order end to end: lines, invoice with billing party, payment
 * attempts (webhooks are the settlement truth — ADR-0039) and credit
 * notes. Booking a bank transfer by hand lives here as well as on the
 * index (separate capability, ADR-0013).
 */
type Props = {
    /** `commerce.view-invoices`: the PDF downloads answer 403 without it. */
    canDownloadDocuments: boolean;
    /** #442: a pending transfer/door order the user may give up. */
    canCancelUnpaid: boolean;
    /** #359: a reminder could go out now (bank transfer, none sent today). */
    canRemind: boolean;
    canExtendDeadline: boolean;
    order: {
        id: string;
        brand: string;
        settlesType: string;
        settlesId: string;
        status: string;
        currency: string;
        totalNet: string;
        totalTax: string;
        totalGross: string;
        taxTreatment: string;
        provider: string | null;
        providerLabel: string | null;
        methodLabel: string | null;
        /** Today in the brand's own calendar — the booking dialog's default day (#359). */
        brandToday: string;
        /** The transfer's due day (Y-m-d), and when the payer was last reminded. */
        settlementDueOn: string | null;
        remindedAt: string | null;
        /** #190: the sweep left product stock alone; check what was handed out. */
        stockNote: string | null;
        paidAt: string | null;
        createdAt: string | null;
        /** #4: §14 Abs. 4 UStG applies above GermanVat's small-amount ceiling. */
        billingAddressRequired: boolean;
        billingParty: {
            organizationName: string | null;
            recipientName: string | null;
            email: string | null;
            addressLine: string | null;
            postalCode: string | null;
            city: string | null;
            countryCode: string | null;
            vatId: string | null;
            hasPostalAddress: boolean;
        } | null;
        /**
         * #295: paid in a predecessor system and copied in by hand — no
         * invoice, refund or payment is ever booked on it here.
         */
        legacy: { source: string; reference: string | null } | null;
    };
    /**
     * Each line with what is left of it to credit (#7, D-0.8.2-1). The
     * generated `Data` type, never a hand-written shape (ADR-0009) — the
     * refund dialog's picker reads `remainingQuantity` off it.
     */
    lines: Konventix.Commerce.Data.OrderCreditLineData[];
    invoice: {
        id: string;
        number: string;
        issuedOn: string;
        dueOn: string;
        totalGross: string;
        documentReady: boolean;
        billingParty: {
            name: string;
            email: string | null;
            city: string | null;
            countryCode: string | null;
            vatId: string | null;
        };
    } | null;
    payments: {
        id: string;
        provider: string;
        providerLabel: string;
        methodLabel: string | null;
        reference: string | null;
        status: string;
        amount: string;
        currency: string;
        externalId: string | null;
        failureReason: string | null;
        receivedAt: string | null;
        failedAt: string | null;
    }[];
    creditNotes: {
        id: string;
        number: string;
        totalGross: string;
        reasonCode: string;
        issuedOn: string;
        documentReady: boolean;
    }[];
    /** ADR-0057 point 8 — every row the order has, withdrawn ones included. */
    reversals: OrderReversal[];
    /** ADR-0057 point 9 / #6 — money the order could not take. */
    unappliedPayment: UnappliedPayment | null;
};

const props = defineProps<Props>();

/** A payment's recorded failure reason; only the app's own codes get a label. */
function failureReasonLabel(reason: string): string {
    return reason === 'superseded'
        ? trans('Replaced by another way to pay')
        : reason;
}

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

/**
 * A reversed payment is not "some non-succeeded state" (ADR-0057's
 * consequences say the detail page must show it as what it is): the money
 * arrived and left again, which reads as loss, not as pending.
 */
function paymentVariant(
    status: string,
): 'default' | 'secondary' | 'destructive' {
    if (status === 'succeeded') {
        return 'default';
    }

    return status === 'failed' || status === 'reversed'
        ? 'destructive'
        : 'secondary';
}

/** The instant the "When" column shows: when money arrived, else when the attempt failed. */
function paymentInstant(payment: Props['payments'][number]): string | null {
    return payment.receivedAt ?? payment.failedAt;
}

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

        <Alert v-if="unappliedPayment">
            <AlertCircle class="size-4" />
            <AlertTitle>{{ $t('Unapplied payment') }}</AlertTitle>
            <AlertDescription>
                {{
                    unappliedPayment.receivedAt
                        ? $t(
                              ':provider reported :amount received :time, and this order is not paid.',
                              {
                                  provider: unappliedPayment.provider,
                                  amount: formatMoney(
                                      unappliedPayment.amount,
                                      unappliedPayment.currency,
                                  ),
                                  time: formatDateTime(
                                      unappliedPayment.receivedAt,
                                  ),
                              },
                          )
                        : $t(
                              ':provider reported :amount received at an unknown time, and this order is not paid.',
                              {
                                  provider: unappliedPayment.provider,
                                  amount: formatMoney(
                                      unappliedPayment.amount,
                                      unappliedPayment.currency,
                                  ),
                              },
                          )
                }}
                {{
                    $t(
                        'The money moved; what happens to it is yours to decide — “Refund unapplied payment” sends it back through the account it came from, without a credit note, since a cancelled order has no document to correct.',
                    )
                }}
                <span
                    v-if="unappliedPayment.externalId"
                    class="font-mono text-xs"
                >
                    {{ unappliedPayment.externalId }}
                </span>
            </AlertDescription>
        </Alert>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
            <Card class="min-w-0 xl:col-span-2">
                <CardHeader>
                    <CardTitle>{{ $t('Lines') }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {{ $t('Item') }}
                                </TableHead>
                                <TableHead align="right">
                                    {{ $t('Qty') }}
                                </TableHead>
                                <TableHead align="right">
                                    {{ $t('Unit net') }}
                                </TableHead>
                                <TableHead align="right">
                                    {{ $t('Tax %') }}
                                </TableHead>
                                <TableHead align="right">
                                    {{ $t('Gross') }}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <template v-for="line in lines" :key="line.id">
                                <TableRow>
                                    <TableCell>{{ line.label }}</TableCell>
                                    <TableCell align="right">
                                        {{ line.quantity }}
                                    </TableCell>
                                    <TableCell align="right">
                                        {{
                                            formatMoney(
                                                line.unitAmountNet,
                                                order.currency,
                                            )
                                        }}
                                    </TableCell>
                                    <TableCell align="right">
                                        {{ line.taxRate }}
                                    </TableCell>
                                    <TableCell align="right">
                                        {{
                                            formatMoney(
                                                line.listGross ??
                                                    line.lineGross,
                                                order.currency,
                                            )
                                        }}
                                    </TableCell>
                                </TableRow>
                                <TableRow
                                    v-for="discount in line.discounts"
                                    :key="`${line.id}-${discount.code}`"
                                    class="text-text-muted"
                                >
                                    <TableCell colspan="4" class="pl-6">
                                        −
                                        {{
                                            $t('Discount (:code)', {
                                                code: discount.code,
                                            })
                                        }}
                                    </TableCell>
                                    <TableCell align="right">
                                        {{
                                            '−' +
                                            formatMoney(
                                                discount.discountGross,
                                                order.currency,
                                            )
                                        }}
                                    </TableCell>
                                </TableRow>
                            </template>
                        </TableBody>
                        <TableFooter>
                            <TableRow>
                                <TableCell colspan="3">
                                    {{ $t('Total') }}
                                </TableCell>
                                <TableCell
                                    align="right"
                                    class="text-text-muted"
                                >
                                    {{
                                        $t('+ :amount tax', {
                                            amount: formatMoney(
                                                order.totalTax,
                                                order.currency,
                                            ),
                                        })
                                    }}
                                </TableCell>
                                <TableCell align="right">
                                    {{
                                        formatMoney(
                                            order.totalGross,
                                            order.currency,
                                        )
                                    }}
                                </TableCell>
                            </TableRow>
                        </TableFooter>
                    </Table>
                    <p class="mt-2 text-xs text-text-muted">
                        {{
                            $t('Tax treatment: :treatment', {
                                treatment: taxTreatmentLabel(
                                    order.taxTreatment,
                                ),
                            })
                        }}
                        <template v-if="order.paidAt">
                            ·
                            {{
                                $t('paid :time', {
                                    time: formatDateTime(order.paidAt),
                                })
                            }}
                        </template>
                        <template v-if="order.provider">
                            ·
                            {{
                                $t('via :provider', {
                                    provider:
                                        order.providerLabel ?? order.provider,
                                })
                            }}
                            <template v-if="order.methodLabel">
                                · {{ order.methodLabel }}
                            </template>
                        </template>
                    </p>
                </CardContent>
            </Card>

            <div class="flex min-w-0 flex-col gap-6">
                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Invoice') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-3 text-sm">
                        <template v-if="invoice">
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <span
                                    class="min-w-0 font-medium wrap-anywhere"
                                    >{{ invoice.number }}</span
                                >
                                <Button
                                    v-if="
                                        canDownloadDocuments &&
                                        invoice.documentReady
                                    "
                                    as-child
                                    variant="outline"
                                    size="sm"
                                >
                                    <a :href="invoiceDocument(invoice.id).url">
                                        <FileText class="size-4" />
                                        {{ 'PDF' }}
                                    </a>
                                </Button>
                            </div>
                            <dl class="grid grid-cols-2 gap-1 text-text-muted">
                                <dt>{{ $t('Issued') }}</dt>
                                <dd class="text-right text-text">
                                    {{ formatCalendarDate(invoice.issuedOn) }}
                                </dd>
                                <dt>{{ $t('Due') }}</dt>
                                <dd class="text-right text-text">
                                    {{ formatCalendarDate(invoice.dueOn) }}
                                </dd>
                                <dt>{{ $t('Amount') }}</dt>
                                <dd class="text-right text-text">
                                    {{
                                        formatMoney(
                                            invoice.totalGross,
                                            order.currency,
                                        )
                                    }}
                                </dd>
                            </dl>
                            <div class="border-t border-border pt-2">
                                <span
                                    class="text-xs font-medium text-text-muted"
                                >
                                    {{ $t('Billing party') }}
                                </span>
                                <p>{{ invoice.billingParty.name }}</p>
                                <p class="wrap-anywhere text-text-muted">
                                    {{ invoice.billingParty.email ?? '—' }}
                                </p>
                                <p class="text-text-muted">
                                    {{
                                        [
                                            invoice.billingParty.city,
                                            invoice.billingParty.countryCode,
                                        ]
                                            .filter(Boolean)
                                            .join(', ') || '—'
                                    }}
                                </p>
                                <p
                                    v-if="invoice.billingParty.vatId"
                                    class="text-text-muted"
                                >
                                    {{
                                        $t('VAT ID :id', {
                                            id: invoice.billingParty.vatId,
                                        })
                                    }}
                                </p>
                            </div>
                        </template>
                        <p v-else class="text-text-muted">
                            {{
                                $t(
                                    'No invoice — this order settles without one.',
                                )
                            }}
                        </p>
                    </CardContent>
                </Card>

                <!--
                    #4: above the 250 € small-amount ceiling (§33 UStDV),
                    §14 Abs. 4 UStG needs the recipient's postal address on
                    the invoice — IssueInvoiceOnOrderPaid withholds the
                    Rechnung rather than issue one missing it. This is the
                    operator's retrofit: complete the party, and for an
                    already-paid order the invoice is issued the moment
                    this form is saved.
                -->
                <Card
                    v-if="order.legacy === null && order.billingAddressRequired"
                >
                    <CardHeader>
                        <CardTitle>{{ $t('Billing address') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-3 text-sm">
                        <template v-if="showBillingAddressForm">
                            <Alert>
                                <AlertCircle class="size-4" />
                                <AlertTitle>{{
                                    $t('Address needed')
                                }}</AlertTitle>
                                <AlertDescription>
                                    {{
                                        $t(
                                            'This order is over 250 € and has no billing address, so no invoice has been issued yet. Complete it below to produce the invoice.',
                                        )
                                    }}
                                </AlertDescription>
                            </Alert>
                            <form
                                class="flex flex-col gap-3"
                                @submit.prevent="submitBillingAddress"
                            >
                                <div class="grid gap-2">
                                    <Label for="billing-recipient">{{
                                        $t('Recipient or organization')
                                    }}</Label>
                                    <Input
                                        id="billing-recipient"
                                        v-model="
                                            billingAddressForm.recipientName
                                        "
                                        :placeholder="$t('Recipient name')"
                                        :aria-invalid="
                                            billingAddressForm.errors
                                                .recipientName
                                                ? true
                                                : undefined
                                        "
                                    />
                                    <Input
                                        id="billing-organization"
                                        v-model="
                                            billingAddressForm.organizationName
                                        "
                                        :placeholder="
                                            $t('Organization (optional)')
                                        "
                                    />
                                    <InputError
                                        :message="
                                            billingAddressForm.errors
                                                .recipientName
                                        "
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="billing-address-line">{{
                                        $t('Street and number')
                                    }}</Label>
                                    <Input
                                        id="billing-address-line"
                                        v-model="billingAddressForm.addressLine"
                                        :aria-invalid="
                                            billingAddressForm.errors
                                                .addressLine
                                                ? true
                                                : undefined
                                        "
                                    />
                                    <InputError
                                        :message="
                                            billingAddressForm.errors
                                                .addressLine
                                        "
                                    />
                                </div>
                                <div class="grid grid-cols-3 gap-2">
                                    <div class="grid gap-2">
                                        <Label for="billing-postal-code">{{
                                            $t('Postal code')
                                        }}</Label>
                                        <Input
                                            id="billing-postal-code"
                                            v-model="
                                                billingAddressForm.postalCode
                                            "
                                            :aria-invalid="
                                                billingAddressForm.errors
                                                    .postalCode
                                                    ? true
                                                    : undefined
                                            "
                                        />
                                        <InputError
                                            :message="
                                                billingAddressForm.errors
                                                    .postalCode
                                            "
                                        />
                                    </div>
                                    <div class="col-span-2 grid gap-2">
                                        <Label for="billing-city">{{
                                            $t('City')
                                        }}</Label>
                                        <Input
                                            id="billing-city"
                                            v-model="billingAddressForm.city"
                                            :aria-invalid="
                                                billingAddressForm.errors.city
                                                    ? true
                                                    : undefined
                                            "
                                        />
                                        <InputError
                                            :message="
                                                billingAddressForm.errors.city
                                            "
                                        />
                                    </div>
                                </div>
                                <div class="grid grid-cols-2 gap-2">
                                    <div class="grid gap-2">
                                        <Label for="billing-country-code">{{
                                            $t('Country code')
                                        }}</Label>
                                        <Input
                                            id="billing-country-code"
                                            v-model="
                                                billingAddressForm.countryCode
                                            "
                                            maxlength="2"
                                            class="uppercase"
                                            :aria-invalid="
                                                billingAddressForm.errors
                                                    .countryCode
                                                    ? true
                                                    : undefined
                                            "
                                        />
                                        <InputError
                                            :message="
                                                billingAddressForm.errors
                                                    .countryCode
                                            "
                                        />
                                    </div>
                                    <div class="grid gap-2">
                                        <Label for="billing-vat-id">{{
                                            $t('VAT ID (optional)')
                                        }}</Label>
                                        <Input
                                            id="billing-vat-id"
                                            v-model="billingAddressForm.vatId"
                                        />
                                        <InputError
                                            :message="
                                                billingAddressForm.errors.vatId
                                            "
                                        />
                                    </div>
                                </div>
                                <div class="flex items-center gap-3">
                                    <Button
                                        type="submit"
                                        :disabled="
                                            billingAddressForm.processing
                                        "
                                    >
                                        {{ $t('Save billing address') }}
                                    </Button>
                                    <span
                                        v-if="billingAddressForm.isDirty"
                                        role="status"
                                        class="text-sm text-warning"
                                    >
                                        {{ $t('Unsaved changes') }}
                                    </span>
                                </div>
                            </form>
                        </template>
                        <template v-else-if="order.billingParty">
                            <p>
                                {{
                                    order.billingParty.organizationName ??
                                    order.billingParty.recipientName ??
                                    '—'
                                }}
                            </p>
                            <p class="text-text-muted">
                                {{
                                    [
                                        order.billingParty.addressLine,
                                        [
                                            order.billingParty.postalCode,
                                            order.billingParty.city,
                                        ]
                                            .filter(Boolean)
                                            .join(' '),
                                        order.billingParty.countryCode,
                                    ]
                                        .filter(Boolean)
                                        .join(', ') || '—'
                                }}
                            </p>
                        </template>
                        <p v-else class="text-text-muted">
                            {{ $t('No billing party on this order.') }}
                        </p>
                    </CardContent>
                </Card>

                <Card v-if="creditNotes.length">
                    <CardHeader>
                        <CardTitle>{{ $t('Credit notes') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-2 text-sm">
                        <div
                            v-for="note in creditNotes"
                            :key="note.id"
                            class="flex items-center justify-between gap-2"
                        >
                            <div>
                                <p class="font-medium">{{ note.number }}</p>
                                <p class="text-xs text-text-muted">
                                    {{ refundReasonLabel(note.reasonCode) }} ·
                                    {{ formatCalendarDate(note.issuedOn) }}
                                </p>
                            </div>
                            <div class="flex items-center gap-2">
                                <span>{{
                                    '-' +
                                    formatMoney(note.totalGross, order.currency)
                                }}</span>
                                <Button
                                    v-if="
                                        canDownloadDocuments &&
                                        note.documentReady
                                    "
                                    as-child
                                    variant="outline"
                                    size="sm"
                                >
                                    <a
                                        :href="creditNoteDocument(note.id).url"
                                        :aria-label="`Download credit note ${note.number} PDF`"
                                    >
                                        <FileText class="size-4" />
                                        {{ 'PDF' }}
                                    </a>
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>{{ $t('Payments') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <p v-if="payments.length === 0" class="text-sm text-text-muted">
                    {{ $t('No payment attempts yet.') }}
                </p>
                <Table v-else>
                    <TableHeader>
                        <TableRow>
                            <TableHead>
                                {{ $t('Provider') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('Status') }}
                            </TableHead>
                            <TableHead align="right">
                                {{ $t('Amount') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('Reference') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('When') }}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow v-for="payment in payments" :key="payment.id">
                            <TableCell>
                                {{ payment.providerLabel }}
                                <p
                                    v-if="payment.methodLabel"
                                    class="text-xs text-text-muted"
                                >
                                    {{ payment.methodLabel }}
                                    <template v-if="payment.reference">
                                        · {{ payment.reference }}
                                    </template>
                                </p>
                            </TableCell>
                            <TableCell>
                                <Badge
                                    :variant="paymentVariant(payment.status)"
                                >
                                    {{ paymentStatusLabel(payment.status) }}
                                </Badge>
                                <p
                                    v-if="payment.failureReason"
                                    class="mt-1 text-xs text-text-muted"
                                >
                                    {{
                                        failureReasonLabel(
                                            payment.failureReason,
                                        )
                                    }}
                                </p>
                            </TableCell>
                            <TableCell align="right">
                                {{
                                    formatMoney(
                                        payment.amount,
                                        payment.currency,
                                    )
                                }}
                            </TableCell>
                            <TableCell class="text-text-muted">
                                {{ payment.externalId ?? '—' }}
                            </TableCell>
                            <TableCell class="text-text-muted">
                                <time
                                    v-if="paymentInstant(payment)"
                                    :datetime="paymentInstant(payment)!"
                                    >{{
                                        formatDateTime(paymentInstant(payment))
                                    }}</time
                                >
                                <template v-else>—</template>
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </CardContent>
        </Card>

        <Card v-if="reversals.length">
            <CardHeader>
                <CardTitle>{{ $t('Reversals') }}</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-3">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Money that left again after it had settled. The sale stands and the invoice is unchanged; a final reversal revives the receivable until the deadline below.',
                        )
                    }}
                </p>
                <Table>
                    <TableCaption class="sr-only">
                        {{ $t('Reversals recorded against this order') }}
                    </TableCaption>
                    <TableHeader>
                        <TableRow>
                            <TableHead>
                                {{ $t('Kind') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('Status') }}
                            </TableHead>
                            <TableHead align="right">
                                {{ $t('Amount') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('Reference') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('Reason') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('Owed again until') }}
                            </TableHead>
                            <TableHead>
                                {{ $t('When') }}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow
                            v-for="reversal in reversals"
                            :key="reversal.id"
                        >
                            <TableCell>
                                {{ reversalKindLabel(reversal.kind) }}
                                <span class="text-xs text-text-muted">
                                    · {{ reversal.provider }}
                                </span>
                            </TableCell>
                            <TableCell>
                                <Badge
                                    :variant="
                                        reversal.status === 'final'
                                            ? 'destructive'
                                            : 'secondary'
                                    "
                                >
                                    {{ reversalStatusLabel(reversal.status) }}
                                </Badge>
                            </TableCell>
                            <TableCell align="right">
                                {{
                                    formatMoney(
                                        reversal.amount,
                                        reversal.currency,
                                    )
                                }}
                                <!-- ADR-0007: the provider's fee is the
                                         organizer's own cost, never a line on
                                         our invoice — and only Stripe
                                         disputes report one. -->
                                <p
                                    v-if="reversal.feeAmount"
                                    class="text-xs text-text-muted"
                                >
                                    {{
                                        $t('+ :amount fee', {
                                            amount: formatMoney(
                                                reversal.feeAmount,
                                                reversal.currency,
                                            ),
                                        })
                                    }}
                                </p>
                            </TableCell>
                            <TableCell
                                class="font-mono text-xs text-text-muted"
                            >
                                {{ reversal.providerReference }}
                            </TableCell>
                            <TableCell class="text-text-muted">
                                {{ reversal.reasonCode ?? '—' }}
                            </TableCell>
                            <TableCell class="text-text-muted">
                                {{
                                    formatCalendarDate(reversal.repayDueOn) ||
                                    '—'
                                }}
                            </TableCell>
                            <TableCell class="text-text-muted">
                                <time
                                    :datetime="
                                        reversal.finalizedAt ??
                                        reversal.occurredAt
                                    "
                                    >{{
                                        formatDateTime(
                                            reversal.finalizedAt ??
                                                reversal.occurredAt,
                                        )
                                    }}</time
                                >
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </CardContent>
        </Card>
    </div>
</template>

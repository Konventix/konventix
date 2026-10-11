<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowLeft,
    CheckCircle2,
    Clock3,
    FileText,
    Landmark,
    RotateCcw,
    Store,
    XCircle,
} from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { taxNote } from '@/lib/purchaseTexts';
import { index as myOrders } from '@/routes/commerce/mine';
import { show as showRegistration } from '@/routes/registration/mine';
import BankTransferInstructions from '../../../components/BankTransferInstructions.vue';
import OnSiteInstructions from '../../../components/OnSiteInstructions.vue';
import { legacySourceLabel, orderStatusLabel } from '../../../lib/labels';

/**
 * One order on its own page — where every hosted checkout lands afterwards,
 * whichever way it ended (bugfix round 2026-09-21, Task 3). Every adapter
 * takes one return URL for success, cancel and failure alike
 * (`ProvidesHostedCheckout`), so this page branches on the order's state
 * and never on the way it was reached.
 *
 * It never decides payment truth either: it displays what the webhook has
 * written. Back from the provider before the notification landed, the
 * order is still pending with a pending attempt, and the page says so —
 * the same sentence `pay/Show.vue` uses — rather than guessing. A payer who
 * cancelled at the provider sees the same state plus the "Pay now" button
 * the list already offers, which is what keeps the cancel path working.
 *
 * Task 17b of the same round: the heading links the registration an order
 * settles (as the list does), and every line links to its registration or
 * its shop product page when the server resolved a URL for it.
 *
 * ADR-0071: an order waiting for a bank transfer or a door payment gets
 * its own banner and the "how to pay" block (`BankTransferInstructions`,
 * `OnSiteInstructions`); its pay link becomes "Choose a different way to
 * pay", because paying another way is still open. A transfer past its due
 * day (`settlementOverdue`, the brand's own calendar) only changes the
 * banner: the instructions stay and nothing says the order is cancelled.
 */
type Order = Konventix.Commerce.Data.MyOrderDetailData;

const props = defineProps<{ order: Order }>();

const statusTone: Record<string, string> = {
    paid: 'bg-success/15 text-success',
    pending: 'bg-warning/15 text-warning-contrast',
    cancelled: 'bg-danger/15 text-danger',
    refunded: 'bg-subtle text-text',
    payment_reversed: 'bg-danger/15 text-danger',
};

const paid = computed(() => props.order.status === 'paid');
const reversed = computed(() => props.order.status === 'payment_reversed');
// A deferred order waits for a person, not a provider (ADR-0071): it gets
// its own banner below, never "waiting for the provider".
const awaitingVia = computed(() => props.order.awaitingSettlementVia ?? null);
const awaitingConfirmation = computed(
    () =>
        props.order.status === 'pending' &&
        props.order.paymentStatus === 'pending' &&
        awaitingVia.value === null,
);
const lastAttemptFailed = computed(
    () =>
        props.order.status === 'pending' &&
        (props.order.paymentStatus === 'failed' ||
            props.order.paymentStatus === 'expired'),
);

const billingLines = computed(() => {
    const party = props.order.billingParty;

    if (party === null) {
        return [];
    }

    return [
        party.organizationName,
        party.recipientName,
        party.addressLine,
        [party.postalCode, party.city].filter(Boolean).join(' '),
        party.countryCode,
    ].filter((line): line is string => Boolean(line));
});
</script>

<template>
    <Head :title="$t('Order')" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 px-4 py-6">
        <Link
            :href="myOrders().url"
            class="inline-flex items-center gap-1.5 text-sm text-text-muted underline-offset-4 hover:underline"
        >
            <ArrowLeft class="size-4" />
            {{ $t('My orders') }}
        </Link>

        <header class="mb-2 space-y-0.5">
            <h1 class="text-xl font-semibold tracking-tight">
                <Link
                    v-if="props.order.settlesType === 'registration'"
                    :href="showRegistration(props.order.settlesId).url"
                    class="underline-offset-4 hover:underline"
                >
                    {{ props.order.settlesLabel }}
                </Link>
                <template v-else>{{ props.order.settlesLabel }}</template>
            </h1>
            <p class="text-sm text-text-muted">
                {{
                    $t('Placed :time', {
                        time: formatDateTime(props.order.placedAt),
                    })
                }}
            </p>
        </header>

        <div
            v-if="paid"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-success"
        >
            <CheckCircle2 class="size-5" />
            <span v-if="props.order.paidAt">
                {{
                    $t('Payment received — you are all set (:time).', {
                        time: formatDateTime(props.order.paidAt),
                    })
                }}
            </span>
            <span v-else>{{ $t('Payment received — you are all set.') }}</span>
            <span v-if="props.order.paymentProviderLabel" class="text-sm">
                {{
                    $t('Paid via :via', {
                        via: [
                            props.order.paymentProviderLabel,
                            props.order.paymentMethodLabel,
                            props.order.paymentReference,
                        ]
                            .filter((part) => part)
                            .join(' · '),
                    })
                }}
            </span>
        </div>

        <div
            v-else-if="reversed"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
        >
            <RotateCcw class="size-5" />
            <span v-if="props.order.repayDueOn">
                {{ $t('Payment reversed — this amount is owed again until') }}
                <time :datetime="props.order.repayDueOn">{{
                    formatCalendarDate(props.order.repayDueOn)
                }}</time
                >.
            </span>
            <span v-else>
                {{ $t('Payment reversed — this amount is owed again.') }}
            </span>
        </div>

        <div
            v-else-if="
                awaitingVia === 'bank_transfer' && props.order.settlementOverdue
            "
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-warning"
        >
            <Landmark class="size-5" />
            <span>{{
                $t(
                    'The payment deadline has passed and your transfer has not reached us yet. Please transfer the amount as soon as possible, using the details below.',
                )
            }}</span>
        </div>

        <div
            v-else-if="awaitingVia === 'bank_transfer'"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-text-muted"
        >
            <Landmark class="size-5" />
            <span>{{
                $t(
                    'Waiting for your bank transfer. Your order is held; your ticket follows once the transfer has reached us.',
                )
            }}</span>
        </div>

        <div
            v-else-if="awaitingVia === 'on_site'"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-text-muted"
        >
            <Store class="size-5" />
            <span>{{
                $t(
                    'You pay at the entrance. Your order is held; your ticket is issued once you have paid at the desk.',
                )
            }}</span>
        </div>

        <div
            v-else-if="awaitingConfirmation"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-text-muted"
        >
            <Clock3 class="size-5" />
            <span>
                {{
                    $t(
                        'Waiting for the payment confirmation from the provider. This page can safely be revisited later.',
                    )
                }}
            </span>
        </div>

        <div
            v-else-if="lastAttemptFailed"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
        >
            <XCircle class="size-5" />
            <span>{{
                $t('The last payment attempt did not go through.')
            }}</span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span
                class="rounded-controls-pill edge-controls-flat px-2 py-0.5 text-xs font-medium capitalize shadow-controls-flat"
                :class="statusTone[props.order.status] ?? 'bg-subtle text-text'"
            >
                {{ orderStatusLabel(props.order.status) }}
            </span>
            <span
                v-if="props.order.invoiceNumber"
                class="text-sm text-text-muted"
            >
                {{
                    $t('Invoice :number', { number: props.order.invoiceNumber })
                }}
            </span>
        </div>

        <BankTransferInstructions
            v-if="props.order.bankTransfer"
            :instructions="props.order.bankTransfer"
            :giro-code-svg="props.order.giroCodeSvg ?? null"
            :invoice-follows="props.order.invoiceFollows"
        />
        <OnSiteInstructions
            v-if="props.order.onSite"
            :instructions="props.order.onSite"
        />

        <Card class="border-border bg-surface">
            <CardHeader>
                <CardTitle>{{ $t('Order summary') }}</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-2 text-sm">
                <div
                    v-for="(line, index) in props.order.lines"
                    :key="index"
                    class="flex items-center justify-between gap-2"
                >
                    <span>
                        {{ line.quantity }}×
                        <Link
                            v-if="line.registrationUrl ?? line.productUrl"
                            :href="
                                line.registrationUrl ?? line.productUrl ?? ''
                            "
                            class="underline-offset-4 hover:underline"
                        >
                            {{ line.label }}
                        </Link>
                        <span v-else>{{ line.label }}</span>
                    </span>
                    <span>{{
                        formatMoney(
                            line.listGross ?? line.lineGross,
                            props.order.currency,
                        )
                    }}</span>
                </div>
                <template v-if="props.order.coupons.length > 0">
                    <div
                        class="mt-2 flex items-center justify-between border-t border-border pt-2"
                    >
                        <span>{{ $t('Subtotal') }}</span>
                        <span>{{
                            formatMoney(
                                props.order.subtotalGross ??
                                    props.order.totalGross,
                                props.order.currency,
                            )
                        }}</span>
                    </div>
                    <div
                        v-for="coupon in props.order.coupons"
                        :key="coupon.code"
                        class="flex items-center justify-between text-text-muted"
                    >
                        <span>{{
                            $t('Discount (:code)', { code: coupon.code })
                        }}</span>
                        <span>{{
                            '−' +
                            formatMoney(
                                coupon.discountGross,
                                props.order.currency,
                            )
                        }}</span>
                    </div>
                </template>
                <div
                    class="mt-2 flex items-center justify-between border-t border-border pt-2 font-semibold"
                >
                    <span>{{ $t('Total') }}</span>
                    <span
                        >{{
                            formatMoney(
                                props.order.totalGross,
                                props.order.currency,
                            )
                        }}
                        {{
                            taxNote('gross', props.order.smallBusinessScheme)
                        }}</span
                    >
                </div>
                <p class="text-xs text-text-muted">
                    {{
                        $t(':net net, includes :tax tax', {
                            net: formatMoney(
                                props.order.totalNet,
                                props.order.currency,
                            ),
                            tax: formatMoney(
                                props.order.totalTax,
                                props.order.currency,
                            ),
                        })
                    }}
                </p>
            </CardContent>
        </Card>

        <Card v-if="billingLines.length > 0" class="border-border bg-surface">
            <CardHeader>
                <CardTitle>{{ $t('Billing address') }}</CardTitle>
            </CardHeader>
            <CardContent class="text-sm">
                <p v-for="(line, index) in billingLines" :key="index">
                    {{ line }}
                </p>
            </CardContent>
        </Card>

        <div class="flex flex-wrap items-center gap-2">
            <Button v-if="props.order.payUrl" as-child>
                <a :href="props.order.payUrl">{{
                    awaitingVia === null
                        ? $t('Pay now')
                        : $t('Choose a different way to pay')
                }}</a>
            </Button>
            <!--
                Paid in a predecessor system and copied in by hand (#295):
                no invoice of ours exists, so the page says where and when
                it was paid instead of offering a document.
            -->
            <p
                v-if="props.order.settledExternally"
                class="text-sm text-text-muted"
            >
                {{
                    $t('Paid via :source on :date', {
                        source: legacySourceLabel(
                            props.order.settledExternally.source,
                        ),
                        date: formatDateTime(
                            props.order.settledExternally.settledAt,
                            { dateStyle: 'medium', timeStyle: undefined },
                        ),
                    })
                }}
            </p>
            <Button v-if="props.order.documentUrl" as-child variant="secondary">
                <a :href="props.order.documentUrl">
                    <FileText class="size-4" />
                    {{
                        props.order.invoicePaid
                            ? $t('Invoice (paid)')
                            : $t('Invoice')
                    }}
                </a>
            </Button>
            <!--
                A refund of a paid order leaves a credit note beside the
                invoice it corrects (ADR-0048 point 2) — one secondary button
                per credit note, linking to the document only once it has
                been generated, exactly as the list does.
            -->
            <template
                v-for="creditNote in props.order.creditNotes"
                :key="creditNote.number"
            >
                <Button
                    v-if="creditNote.documentUrl"
                    as-child
                    variant="secondary"
                >
                    <a :href="creditNote.documentUrl">
                        <FileText class="size-4" />
                        {{
                            $t('Credit note :number', {
                                number: creditNote.number,
                            })
                        }}
                    </a>
                </Button>
                <span
                    v-else
                    class="inline-flex items-center gap-1.5 text-xs text-text-muted"
                >
                    <FileText class="size-4" />
                    {{
                        $t('Credit note :number', {
                            number: creditNote.number,
                        })
                    }}
                </span>
            </template>
        </div>
    </div>
</template>

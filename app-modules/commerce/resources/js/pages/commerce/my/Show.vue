<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, FileText } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime } from '@/lib/datetime';
import { index as myOrders } from '@/routes/commerce/mine';
import { show as showRegistration } from '@/routes/registration/mine';
import BankTransferInstructions from '../../../components/BankTransferInstructions.vue';
import FulfillmentNote from '../../../components/FulfillmentNote.vue';
import MyOrderStatusBanner from '../../../components/MyOrderStatusBanner.vue';
import MyOrderSummaryCard from '../../../components/MyOrderSummaryCard.vue';
import OnSiteInstructions from '../../../components/OnSiteInstructions.vue';
import PickupCodeCard from '../../../components/PickupCodeCard.vue';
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
    abandoned: 'bg-subtle text-text-muted',
};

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

        <MyOrderStatusBanner :order="props.order" />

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

        <MyOrderSummaryCard :order="props.order" />

        <!-- F5b (ADR-0087): where the goods of a pickup order are collected. -->
        <Card v-if="props.order.fulfillment" class="border-border bg-surface">
            <CardHeader>
                <CardTitle>{{ $t('Collection') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <FulfillmentNote
                    :type="props.order.fulfillment.type"
                    :pickup-point-name="props.order.fulfillment.pickupPointName"
                    :pickup-address="props.order.fulfillment.pickupAddress"
                    context="order"
                />
            </CardContent>
        </Card>

        <!--
            F5c (ADR-0087 point 5): the pickup code and its QR, once a pickup
            order is paid. Whoever shows it collects (D-COM-23).
        -->
        <PickupCodeCard
            v-if="props.order.pickup"
            :pickup="props.order.pickup"
        />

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
                    props.order.awaitingSettlementVia === null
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

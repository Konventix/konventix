<script setup lang="ts">
import { CheckCircle2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { fulfillmentStatusLabel } from '../lib/labels';

/**
 * The pickup code of a paid pickup order (F5c, D-COM-22, ADR-0087 point 5):
 * the code in large type — selectable, readable aloud — beside its QR, and
 * where each goods line stands (D-COM-24). The typed code says what the QR
 * says, for everyone who cannot scan (ADR-0055). Whoever shows the code
 * collects (D-COM-23), and the card says so; the forfeit note (D-COM-29)
 * sits in the pickup point's own card above it. Once nothing is left to hand
 * over the code is no longer offered as the thing to show.
 *
 * `qrSvg` is the server's SVG, the same form `BankTransferInstructions`
 * inlines for the GiroCode.
 */
const props = defineProps<{
    pickup: Konventix.Commerce.Data.MyPickupData;
}>();

function collected(line: Konventix.Commerce.Data.PickupLineData): string {
    if (line.status === 'handed_over') {
        return fulfillmentStatusLabel('handed_over');
    }

    if (line.handedOverQuantity > 0) {
        return trans(':done of :total handed over', {
            done: String(line.handedOverQuantity),
            total: String(line.quantity - line.creditedQuantity),
        });
    }

    return line.status === null ? '' : fulfillmentStatusLabel(line.status);
}

const statusLines = computed(() =>
    props.pickup.lines.map((line) => ({
        id: line.orderLineId,
        label: line.label,
        quantity: line.quantity,
        status: collected(line),
    })),
);
</script>

<template>
    <Card class="border-border bg-surface" data-test="pickup-code-card">
        <CardHeader>
            <CardTitle>{{ $t('Your pickup code') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4 text-sm">
            <div
                v-if="!props.pickup.open"
                role="status"
                class="flex items-center gap-2 text-success"
                data-test="pickup-complete"
            >
                <CheckCircle2 class="size-5 shrink-0" aria-hidden="true" />
                <span>{{
                    $t('Everything in this order has been handed over.')
                }}</span>
            </div>

            <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                <div class="flex flex-1 flex-col gap-3">
                    <p
                        class="font-mono text-3xl font-semibold tracking-widest break-all"
                        data-test="pickup-code"
                    >
                        {{ props.pickup.code }}
                    </p>
                    <p class="text-text-muted">
                        {{
                            $t(
                                'Show this code, or let the QR code be scanned, when you collect your order. Whoever shows the code gets the goods, so keep it to yourself.',
                            )
                        }}
                    </p>
                    <p
                        v-if="props.pickup.open && props.pickup.minimumAge"
                        class="font-medium text-text"
                        data-test="pickup-age-note"
                    >
                        {{
                            $t(
                                'Bring photo ID: part of this order is for people aged :age or over, and the age is checked when it is handed over.',
                                { age: String(props.pickup.minimumAge) },
                            )
                        }}
                    </p>
                </div>

                <div
                    role="img"
                    :aria-label="$t('QR code of your pickup code')"
                    class="size-44 shrink-0 [&>svg]:size-full"
                    data-test="pickup-qr"
                    v-html="props.pickup.qrSvg"
                />
            </div>

            <ul
                v-if="statusLines.length > 0"
                class="flex flex-col gap-1 border-t border-border pt-3"
                data-test="pickup-lines"
            >
                <li
                    v-for="line in statusLines"
                    :key="line.id"
                    class="flex items-start justify-between gap-3"
                >
                    <span class="min-w-0 break-words"
                        >{{ line.quantity }}× {{ line.label }}</span
                    >
                    <span class="shrink-0 text-text-muted">{{
                        line.status
                    }}</span>
                </li>
            </ul>
        </CardContent>
    </Card>
</template>

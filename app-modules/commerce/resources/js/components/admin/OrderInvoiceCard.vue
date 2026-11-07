<script setup lang="ts">
import { FileText } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCalendarDate } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { document as invoiceDocument } from '@/routes/admin/invoices';

/** The invoice the order produced, with its billing party and PDF link. */
defineProps<{
    order: Konventix.Commerce.Data.CommerceOrderDetailOrderData;
    invoice: Konventix.Commerce.Data.CommerceOrderInvoiceData | null;
    /** `commerce.view-invoices`: the PDF downloads answer 403 without it. */
    canDownloadDocuments: boolean;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Invoice') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3 text-sm">
            <template v-if="invoice">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="min-w-0 font-medium wrap-anywhere">{{
                        invoice.number
                    }}</span>
                    <Button
                        v-if="canDownloadDocuments && invoice.documentReady"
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
                        {{ formatMoney(invoice.totalGross, order.currency) }}
                    </dd>
                </dl>
                <div class="border-t border-border pt-2">
                    <span class="text-xs font-medium text-text-muted">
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
                {{ $t('No invoice — this order settles without one.') }}
            </p>
        </CardContent>
    </Card>
</template>

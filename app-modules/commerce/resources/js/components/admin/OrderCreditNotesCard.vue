<script setup lang="ts">
import { FileText } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCalendarDate } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { document as creditNoteDocument } from '@/routes/admin/credit-notes';
import { refundReasonLabel } from '../../lib/labels';

/** The credit notes a refund left beside the invoice. */
defineProps<{
    order: Konventix.Commerce.Data.CommerceOrderDetailOrderData;
    creditNotes: Konventix.Commerce.Data.CommerceOrderCreditNoteData[];
    /** `commerce.view-invoices`: the PDF downloads answer 403 without it. */
    canDownloadDocuments: boolean;
}>();
</script>

<template>
    <Card>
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
                        '-' + formatMoney(note.totalGross, order.currency)
                    }}</span>
                    <Button
                        v-if="canDownloadDocuments && note.documentReady"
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
</template>

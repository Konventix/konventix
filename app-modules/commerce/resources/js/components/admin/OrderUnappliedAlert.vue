<script setup lang="ts">
import { AlertCircle } from '@lucide/vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';

/** ADR-0057 point 9 / #6: money the order could not take, and what to do about it. */
defineProps<{ unapplied: Konventix.Commerce.Data.UnappliedPaymentData }>();
</script>

<template>
    <Alert>
        <AlertCircle class="size-4" />
        <AlertTitle>{{ $t('Unapplied payment') }}</AlertTitle>
        <AlertDescription>
            {{
                unapplied.receivedAt
                    ? $t(
                          ':provider reported :amount received :time, and this order is not paid.',
                          {
                              provider: unapplied.provider,
                              amount: formatMoney(
                                  unapplied.amount,
                                  unapplied.currency,
                              ),
                              time: formatDateTime(unapplied.receivedAt),
                          },
                      )
                    : $t(
                          ':provider reported :amount received at an unknown time, and this order is not paid.',
                          {
                              provider: unapplied.provider,
                              amount: formatMoney(
                                  unapplied.amount,
                                  unapplied.currency,
                              ),
                          },
                      )
            }}
            {{
                $t(
                    'The money moved; what happens to it is yours to decide — “Refund unapplied payment” sends it back through the account it came from, without a credit note, since a cancelled order has no document to correct.',
                )
            }}
            <span v-if="unapplied.externalId" class="font-mono text-xs">
                {{ unapplied.externalId }}
            </span>
        </AlertDescription>
    </Alert>
</template>

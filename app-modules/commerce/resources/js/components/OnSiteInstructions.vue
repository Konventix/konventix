<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/money';

/**
 * "Pay at the entrance" (spec §5.2): the amount, the order number to give
 * at the desk, and the brand's own note. Nothing here looks like a ticket —
 * none exists until the payment is booked at the door.
 */
const props = defineProps<{
    instructions: Konventix.Commerce.Data.OnSiteInstructionsData;
}>();
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader>
            <CardTitle>{{ $t('Pay at the entrance') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3 text-sm">
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                <dt class="text-text-muted">{{ $t('Amount') }}</dt>
                <dd class="font-semibold">
                    {{
                        formatMoney(
                            props.instructions.amount,
                            props.instructions.currency,
                        )
                    }}
                </dd>
                <dt class="text-text-muted">
                    {{ $t('Give this order number at the desk') }}
                </dt>
                <dd class="font-mono font-semibold">
                    {{ props.instructions.reference }}
                </dd>
            </dl>
            <p
                v-if="props.instructions.instructions"
                class="whitespace-pre-line text-text-muted"
            >
                {{ props.instructions.instructions }}
            </p>
        </CardContent>
    </Card>
</template>

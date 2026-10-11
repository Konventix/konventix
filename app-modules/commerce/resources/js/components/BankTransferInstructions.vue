<script setup lang="ts">
import { Copy } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCalendarDate } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';

/**
 * "How to pay" for a bank transfer (ADR-0071 point 5, spec §5.1): the
 * brand's account, the amount, the deadline and the payment reference, as
 * selectable text first — copying is only the convenience on top, and
 * `navigator.clipboard` is missing over plain HTTP (same stance as
 * `StripeAccountCard`). The GiroCode is the server's SVG; the text beside
 * it says the same thing for everyone who cannot scan (ADR-0055), and a
 * null SVG (no code for this amount) leaves the text block alone.
 *
 * `invoiceFollows` is the server's answer (`MyOrderDetailData`): the
 * reference is the order reference while the invoice waits for an
 * address, but an order that already holds a paid invoice is never told
 * an invoice follows.
 */
const props = defineProps<{
    instructions: Konventix.Commerce.Data.BankTransferInstructionsData;
    giroCodeSvg: string | null;
    invoiceFollows: boolean;
}>();

const copied = ref<string | null>(null);

async function copy(what: string, value: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(value);
        copied.value = what;
    } catch {
        copied.value = null;
    }
}
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader>
            <CardTitle>{{ $t('How to pay') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4 text-sm">
            <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                <dl
                    class="grid flex-1 grid-cols-[auto_minmax(0,1fr)] items-center gap-x-4 gap-y-2"
                >
                    <dt class="text-text-muted">{{ $t('Account holder') }}</dt>
                    <dd class="font-medium">
                        {{ props.instructions.accountHolder }}
                    </dd>

                    <dt class="text-text-muted">{{ $t('IBAN') }}</dt>
                    <dd class="flex items-center gap-2">
                        <span class="min-w-0 font-mono break-all">{{
                            props.instructions.ibanGrouped
                        }}</span>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('Copy IBAN')"
                            @click="
                                copy(trans('IBAN'), props.instructions.iban)
                            "
                        >
                            <Copy class="size-4" />
                        </Button>
                    </dd>

                    <template v-if="props.instructions.bic">
                        <dt class="text-text-muted">{{ $t('BIC') }}</dt>
                        <dd class="font-mono">{{ props.instructions.bic }}</dd>
                    </template>

                    <dt class="text-text-muted">{{ $t('Bank name') }}</dt>
                    <dd>{{ props.instructions.bankName }}</dd>

                    <dt class="text-text-muted">{{ $t('Amount') }}</dt>
                    <dd class="font-semibold">
                        {{
                            formatMoney(
                                props.instructions.amount,
                                props.instructions.currency,
                            )
                        }}
                    </dd>

                    <template v-if="props.instructions.dueOn">
                        <dt class="text-text-muted">{{ $t('Pay by') }}</dt>
                        <dd>
                            <time :datetime="props.instructions.dueOn">{{
                                formatCalendarDate(props.instructions.dueOn)
                            }}</time>
                        </dd>
                    </template>

                    <dt class="text-text-muted">
                        {{ $t('Payment reference') }}
                    </dt>
                    <dd class="flex items-center gap-2">
                        <span
                            class="min-w-0 font-mono font-semibold break-all"
                            >{{ props.instructions.purpose }}</span
                        >
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('Copy payment reference')"
                            @click="
                                copy(
                                    trans('Payment reference'),
                                    props.instructions.purpose,
                                )
                            "
                        >
                            <Copy class="size-4" />
                        </Button>
                    </dd>
                </dl>

                <div
                    v-if="props.giroCodeSvg"
                    class="flex flex-col items-center gap-2"
                >
                    <div
                        role="img"
                        :aria-label="
                            $t(
                                'GiroCode — scan it with your banking app to fill in the transfer.',
                            )
                        "
                        class="size-40 shrink-0 rounded-surfaces-panel bg-surface p-1 [&>svg]:size-full"
                        v-html="props.giroCodeSvg"
                    />
                    <p class="max-w-40 text-center text-xs text-text-muted">
                        {{
                            $t(
                                'GiroCode — scan it with your banking app to fill in the transfer.',
                            )
                        }}
                    </p>
                </div>
            </div>

            <p role="status" class="text-xs text-success">
                <template v-if="copied !== null">{{
                    $t(':what copied to the clipboard.', { what: copied })
                }}</template>
            </p>

            <p class="text-text-muted">
                {{
                    $t(
                        'Please quote exactly this payment reference so the transfer can be matched to your order.',
                    )
                }}
            </p>
            <p v-if="props.invoiceFollows" class="text-text-muted">
                {{
                    $t(
                        'Your invoice follows once your billing address is complete. Until then, use the order reference above.',
                    )
                }}
            </p>
        </CardContent>
    </Card>
</template>

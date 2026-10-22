<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Clock3, RotateCcw, XCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useFormField } from '@/composables/useFormField';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { fulfilmentNote, taxNote } from '@/lib/purchaseTexts';
import { show as showMyOrder } from '@/routes/commerce/mine';
import { choose as chooseAccount } from '@/routes/commerce/pay';
import AwaitingSettlementNotice from '../../components/AwaitingSettlementNotice.vue';
import PaymentChoiceList from '../../components/PaymentChoiceList.vue';
import { describedByIds } from '../../lib/paymentChoice';

/**
 * Public checkout for an `instant`-settled registration (ADR-0039). This
 * page never decides payment truth — it displays whatever state the
 * webhook has written, and a pending state after returning from the
 * provider simply means the notification has not landed yet.
 *
 * Since ADR-0066 this is **step one of two** (D-CPL-07): it names the order
 * and offers the settlement accounts, and nothing legal at all. Which texts
 * apply may depend on the provider, so the provider is chosen here and the
 * texts are listed on `pay/Confirm.vue`, together with the one accept
 * control. The offer is one choice list with the default ticked in advance
 * and one Continue (ADR-0091, D-COM-37, `PaymentChoiceList`). A brand with a
 * single account never sees this page — the server redirects straight to the
 * confirmation with that provider resolved.
 */
type Props = {
    registrationId: string;
    order: {
        id: string;
        status: string;
        currency: string;
        /**
         * The §19 UStG election as settlement resolved it for this order
         * (#244): no VAT is charged at all then, and the total's label says
         * so rather than claiming one.
         */
        smallBusinessScheme: boolean;
        totalNet: string;
        totalTax: string;
        totalGross: string;
        lines: Konventix.Commerce.Data.MyOrderLineData[];
    };
    accounts: Konventix.Commerce.Data.CheckoutAccountData[];
    /** The account id ticked in advance (`DefaultPaymentMethod`), null while nothing is offered. */
    defaultChoice: string | null;
    paymentStatus: string | null;
    /**
     * #131 — the moment this order's payment window closes, ISO-8601.
     * Sixty minutes from placement on a brand that offers a hosted
     * checkout; null on one that settles by bank transfer, where a transfer
     * takes as long as it takes and nothing sweeps the order. On an order
     * awaiting a transfer it is the end of the due day — shown, never
     * enforced (ADR-0071 point 7) — so it is not worded as a hold then.
     */
    holdUntil: string | null;
    payable: boolean;
    /** Why not, in the payer's own words — null while `payable` is true. */
    refusalReason: string | null;
    /**
     * ADR-0057 point 4 — the day a reversed order's money is owed back by,
     * from the newest final reversal. Null for every other status.
     */
    repayDueOn: string | null;
    /**
     * #358: `bank_transfer` or `on_site` while the order awaits a deferred
     * settlement, null otherwise. Such an order is held without a clock and
     * stays payable past its due day, so neither the hold notice nor the
     * provider banner is true of it.
     */
    awaitingSettlementVia: string | null;
    /** The transfer's due day (a calendar date), null at the entrance. */
    settlementDueOn: string | null;
};

const props = defineProps<Props>();

// A refused account (unknown, not offered, or another brand's) comes back
// as a redirect-with-errors, same as any other rejected form field —
// Inertia shares it on `errors.account` for the page that follows.
const page = usePage();
const accountError = computed(() => page.props.errors.account);
// #180: the refusal is about the choice list, which names it.
const accountField = useFormField('account', { scope: 'pay-show' });

/**
 * A visible, explained time limit rather than a ticking counter
 * (.ai/rules/js.md, ADR-0055 point 4): the window is never extended, so the
 * page states the deadline once and says what happens at it.
 */
const holdUntilLabel = computed(() =>
    props.holdUntil === null ? null : formatDateTime(props.holdUntil),
);

// Continue disables while its request is in flight.
const starting = ref(false);

function choose(accountId: string): void {
    starting.value = true;
    router.post(
        chooseAccount(props.registrationId).url,
        { account: accountId },
        { onFinish: () => (starting.value = false) },
    );
}

const paid = computed(() => props.order.status === 'paid');

/**
 * ADR-0057 point 3: the sale stands and the amount is owed again. Its own
 * notice rather than a variant of "unpaid" — the payer already paid once,
 * and the page must say why it is asking a second time.
 */
const reversed = computed(() => props.order.status === 'payment_reversed');
// A pending transfer or door payment waits for a person, not for a
// provider's webhook (ADR-0071): the banner below would be false for it.
const awaitingConfirmation = computed(
    () =>
        !paid.value &&
        props.paymentStatus === 'pending' &&
        props.awaitingSettlementVia === null,
);
const lastAttemptFailed = computed(
    () =>
        !paid.value &&
        (props.paymentStatus === 'failed' || props.paymentStatus === 'expired'),
);

const holdNoticeShown = computed(
    () =>
        props.payable &&
        holdUntilLabel.value !== null &&
        props.awaitingSettlementVia === null,
);

/**
 * ADR-0055 point 4: the choice list is described by the deadline and the
 * status the page shows above it — whichever of them apply right now — and
 * by the sentence about what is agreed to next.
 */
const choiceDescribedBy = computed(() =>
    describedByIds(
        reversed.value && 'pay-reversed-notice',
        awaitingConfirmation.value && 'pay-awaiting-notice',
        lastAttemptFailed.value && 'pay-failed-notice',
        holdNoticeShown.value && 'pay-hold-notice',
        'pay-agreement-notice',
    ),
);
</script>

<template>
    <Head :title="$t('Payment')" />

    <div
        class="mx-auto flex w-full max-w-xl flex-col gap-6 p-6 text-text lg:p-8"
    >
        <h1 class="text-2xl font-semibold">{{ $t('Payment') }}</h1>

        <Card class="border-border bg-surface">
            <CardHeader>
                <CardTitle>{{ $t('Order summary') }}</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-2 text-sm">
                <div
                    v-for="(line, index) in props.order.lines"
                    :key="index"
                    class="flex items-start justify-between gap-3"
                >
                    <span class="min-w-0 break-words">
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
                        <template v-else>{{ line.label }}</template>
                    </span>
                    <span class="shrink-0 tabular-nums">{{
                        formatMoney(line.lineGross, props.order.currency)
                    }}</span>
                </div>
                <div
                    class="mt-2 flex items-baseline justify-between gap-3 border-t border-border pt-2 font-semibold"
                >
                    <span>{{ $t('Total') }}</span>
                    <span class="shrink-0 tabular-nums">{{
                        formatMoney(
                            props.order.totalGross,
                            props.order.currency,
                        )
                    }}</span>
                </div>
                <p class="text-right text-xs text-text-muted">
                    {{ taxNote('gross', props.order.smallBusinessScheme) }}
                </p>
                <p class="text-right text-xs text-text-muted">
                    {{
                        $t('includes :amount tax', {
                            amount: formatMoney(
                                props.order.totalTax,
                                props.order.currency,
                            ),
                        })
                    }}
                </p>
            </CardContent>
        </Card>

        <div
            v-if="reversed"
            id="pay-reversed-notice"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
        >
            <RotateCcw class="size-5" />
            <span v-if="props.repayDueOn">
                {{ $t('Payment reversed — owed again until') }}
                <time :datetime="props.repayDueOn">{{
                    formatCalendarDate(props.repayDueOn)
                }}</time
                >.
            </span>
            <span v-else>{{ $t('Payment reversed — owed again.') }}</span>
        </div>

        <div
            v-if="paid"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-success"
        >
            <CheckCircle2 class="size-5" />
            <span>{{ $t('Payment received — you are all set.') }}</span>
        </div>

        <div
            v-else-if="awaitingConfirmation"
            id="pay-awaiting-notice"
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

        <template v-if="!paid">
            <div
                v-if="lastAttemptFailed"
                id="pay-failed-notice"
                role="status"
                class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
            >
                <XCircle class="size-5" />
                <span>{{
                    $t('The last payment attempt did not go through.')
                }}</span>
            </div>

            <p
                v-if="holdNoticeShown && holdUntilLabel"
                id="pay-hold-notice"
                role="status"
                class="text-sm text-text-muted"
            >
                {{
                    $t(
                        'Your place is held until :time. After that the order is released and the place goes back on sale.',
                        { time: holdUntilLabel },
                    )
                }}
            </p>

            <!--
                #358: an order awaiting a transfer or a door payment has a due
                day at most, never a release — it stays payable past it
                (ADR-0071 point 7). The full instructions live on the order
                page.
            -->
            <AwaitingSettlementNotice
                v-if="props.payable"
                :via="props.awaitingSettlementVia"
                variant="summary"
                :due-on="props.settlementDueOn"
                :order-url="showMyOrder(props.order.id).url"
            />

            <p
                v-if="!props.payable"
                role="status"
                class="rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-sm text-danger"
            >
                {{ props.refusalReason }}
            </p>

            <template v-if="props.payable">
                <!--
                    #75: how and when what was bought arrives, stated before
                    the order is concluded rather than only in the
                    confirmation mail.
                -->
                <p class="text-sm text-text-muted">
                    {{ fulfilmentNote(props.accounts.length > 0) }}
                </p>

                <div
                    v-if="props.accounts.length > 0"
                    class="flex flex-col items-start gap-2"
                >
                    <PaymentChoiceList
                        :accounts="props.accounts"
                        :default-choice="props.defaultChoice"
                        :continue-label="
                            lastAttemptFailed || awaitingConfirmation
                                ? $t('Try again')
                                : $t('Continue')
                        "
                        :described-by="choiceDescribedBy"
                        :continue-described-by="
                            accountField.describedBy(accountError)
                        "
                        :member-attrs="accountField.memberAttrs(accountError)"
                        :disabled="!props.payable"
                        :busy="starting"
                        @continue="choose"
                    />

                    <p
                        id="pay-agreement-notice"
                        role="status"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'You will see what you are agreeing to before the order is placed.',
                            )
                        }}
                    </p>

                    <InputError
                        :id="accountField.errorId"
                        :message="accountError"
                    />
                </div>
            </template>
        </template>
    </div>
</template>

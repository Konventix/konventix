<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { CheckCircle2, RotateCcw, XCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { fulfilmentNote, taxNote } from '@/lib/purchaseTexts';
import { show as showMyOrder } from '@/routes/commerce/mine';
import { choose as chooseOrderAccount } from '@/routes/commerce/pay/order';
import AwaitingSettlementNotice from '../../components/AwaitingSettlementNotice.vue';
import CartBillingFields from '../../components/CartBillingFields.vue';
import PaymentChoiceList from '../../components/PaymentChoiceList.vue';
import {
    choiceAfterRefusal,
    describedByIds,
    hasBillingErrors,
} from '../../lib/paymentChoice';

/**
 * The way back to an order whose payment failed (GitLab #5) — a cart order
 * (ADR-0047), which has no registration ULID to be addressed by, so this
 * page is addressed by the order itself.
 *
 * Deliberately not the cart page: a payer who kept shopping after an
 * abandoned checkout has a second, open cart, and a page that showed "the
 * newest cart" would show the wrong one and check *it* out. Here the order
 * is named, so what is on screen is what the mail was about.
 *
 * The reservation is the first placement's, never renewed by arriving here
 * (`ExpireCarts` owns when it ends, ADR-0047 point 4). Once it has run out
 * the server says so in `refusalReason` and this page states it instead of
 * offering a button that cannot help — a payer holding a mail deserves the
 * sentence rather than an error page.
 *
 * Since ADR-0066 this is **step one of two** (D-CPL-07), exactly as
 * `pay/Show.vue` is: the order and the settlement accounts, and nothing
 * legal. The texts are listed on `pay/Confirm.vue` with the one accept
 * control, because which of them apply may depend on the provider chosen
 * here. The offer is one choice list with the default ticked in advance and
 * one Continue (ADR-0091, D-COM-37, `PaymentChoiceList`). A brand with a
 * single account is redirected past this page.
 *
 * #619: an order whose lines all allow invoice, and that has none yet,
 * offers it last in the list (id `invoice`); ticked, it asks for the billing
 * address in the list's `details` slot (`CartBillingFields`), which the
 * server takes onto the order when the invoice is issued.
 */

type Props = {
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
     * The first placement's deadline, ISO-8601, or null when there is none.
     * On an order awaiting a transfer it is the end of the due day — shown,
     * never enforced (ADR-0071 point 7) — so it is not worded as a hold then.
     */
    holdUntil: string | null;
    /**
     * ADR-0057 point 4 — the day a reversed order's money is owed back by,
     * from the newest final reversal. Null for every other status.
     */
    repayDueOn: string | null;
    payable: boolean;
    /** Why not, in the payer's own words — null while `payable` is true. */
    refusalReason: string | null;
    /**
     * #358: `bank_transfer` or `on_site` while the order awaits a deferred
     * settlement, null otherwise. Such an order is held without a clock and
     * stays payable past its due day.
     */
    awaitingSettlementVia: string | null;
    /** The transfer's due day (a calendar date), null at the entrance. */
    settlementDueOn: string | null;
};

const props = defineProps<Props>();

const page = usePage();
const accountError = computed(() => page.props.errors.account);
// #180: the refusal is about the choice list, which names it.
const accountField = useFormField('account', { scope: 'pay-order' });

// Continue disables while its request is in flight — same rule as
// `pay/Show.vue`.
const starting = ref(false);

/** #619: the address an invoice needs; DE by default, as on the cart. */
const billingAddressLine = ref('');
const billingPostalCode = ref('');
const billingCity = ref('');
const billingCountryCode = ref('DE');
const billingOrganizationName = ref('');
const billingVatId = ref('');

const offersInvoice = computed(() =>
    props.accounts.some((account) => account.id === 'invoice'),
);

/** A refused billing field renders with its error, the invoice ticked again. */
const billingRefused = computed(() =>
    hasBillingErrors(page.props.errors as Record<string, string | undefined>),
);
const defaultChoice = computed(() =>
    choiceAfterRefusal(
        props.accounts,
        props.defaultChoice,
        billingRefused.value,
        false,
    ),
);

function choose(accountId: string): void {
    starting.value = true;
    router.post(
        chooseOrderAccount(props.order.id).url,
        accountId === 'invoice'
            ? {
                  account: accountId,
                  billingOrganizationName:
                      billingOrganizationName.value || null,
                  billingAddressLine: billingAddressLine.value || null,
                  billingPostalCode: billingPostalCode.value || null,
                  billingCity: billingCity.value || null,
                  billingCountryCode: billingCountryCode.value || null,
                  billingVatId: billingVatId.value || null,
              }
            : { account: accountId },
        {
            // A refused billing field keeps what was typed, and focus lands
            // on the first one.
            preserveState: 'errors',
            onError: () => focusFirstInvalid(),
            onFinish: () => (starting.value = false),
        },
    );
}

/**
 * The paid branch this page lacked (bugfix round 2026-09-21, Task 3): a
 * provider used to send a successful payer back here, and the page greeted
 * them with the red "already settled" refusal. Checkouts return to
 * `/my/orders/{order}` now, but this page is still reachable from a mail
 * or a bookmark, so a paid order reads as a confirmation here too.
 */
const paid = computed(() => props.order.status === 'paid');

const lastAttemptFailed = computed(
    () =>
        !paid.value &&
        (props.paymentStatus === 'failed' || props.paymentStatus === 'expired'),
);

const reversed = computed(() => props.order.status === 'payment_reversed');

/**
 * A visible, explained time limit rather than a ticking counter
 * (.ai/rules/js.md, ADR-0055 point 4): the hold is never extended, so the
 * page states the deadline once and says what happens at it.
 */
const holdUntilLabel = computed(() =>
    props.holdUntil === null ? null : formatDateTime(props.holdUntil),
);

const holdNoticeShown = computed(
    () =>
        props.payable &&
        holdUntilLabel.value !== null &&
        !reversed.value &&
        props.awaitingSettlementVia === null,
);

/**
 * ADR-0055 point 4: the choice list is described by the deadline and the
 * status shown above it — whichever of them apply right now — and by the
 * sentence about what is agreed to next.
 */
const choiceDescribedBy = computed(() =>
    describedByIds(
        reversed.value && 'pay-order-reversed-notice',
        !reversed.value && lastAttemptFailed.value && 'pay-order-failed-notice',
        holdNoticeShown.value && 'pay-order-hold-notice',
        'pay-order-agreement-notice',
    ),
);
</script>

<template>
    <Head :title="$t('Pay for your order')" />

    <div
        class="mx-auto flex w-full max-w-xl flex-col gap-6 p-6 text-text lg:p-8"
    >
        <h1 class="text-2xl font-semibold">{{ $t('Pay for your order') }}</h1>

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
            v-if="paid"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-success"
        >
            <CheckCircle2 class="size-5" />
            <span>{{ $t('Payment received — you are all set.') }}</span>
        </div>

        <div
            v-else-if="reversed"
            id="pay-order-reversed-notice"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
        >
            <RotateCcw class="size-5" />
            <span v-if="props.repayDueOn">
                {{ $t('Payment reversed — this amount is owed again until') }}
                <time :datetime="props.repayDueOn">{{
                    formatCalendarDate(props.repayDueOn)
                }}</time
                >.
            </span>
            <span v-else>
                {{ $t('Payment reversed — this amount is owed again.') }}
            </span>
        </div>

        <div
            v-else-if="lastAttemptFailed"
            id="pay-order-failed-notice"
            role="status"
            class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
        >
            <XCircle class="size-5" />
            <span>{{
                $t('The last payment attempt did not go through.')
            }}</span>
        </div>

        <!--
            #186: a reversed order is payable long past the reservation the
            first payment used, so the hold is no longer the deadline that
            binds it — the banner above names the one that does.
        -->
        <p
            v-if="holdNoticeShown && holdUntilLabel"
            id="pay-order-hold-notice"
            role="status"
            class="text-sm text-text-muted"
        >
            {{
                $t(
                    'Your reservation is held until :time. After that the order is released and the items go back on sale.',
                    { time: holdUntilLabel },
                )
            }}
        </p>

        <!--
            #358: an order awaiting a transfer or a door payment has a due day
            at most, never a release — it stays payable past it (ADR-0071
            point 7). The full instructions live on the order page.
        -->
        <AwaitingSettlementNotice
            v-if="props.payable"
            :via="props.awaitingSettlementVia"
            variant="summary"
            :due-on="props.settlementDueOn"
            :order-url="showMyOrder(props.order.id).url"
        />

        <p
            v-if="!props.payable && !paid"
            role="status"
            class="rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-sm text-danger"
        >
            {{ props.refusalReason }}
        </p>

        <template v-if="props.payable">
            <!--
                #75: how and when what was bought arrives, stated before the
                order is concluded rather than only in the confirmation mail.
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
                    :default-choice="defaultChoice"
                    :continue-label="
                        lastAttemptFailed ? $t('Try again') : $t('Continue')
                    "
                    :described-by="choiceDescribedBy"
                    :continue-described-by="
                        accountField.describedBy(accountError)
                    "
                    :member-attrs="accountField.memberAttrs(accountError)"
                    :disabled="!props.payable"
                    :busy="starting"
                    @continue="choose"
                >
                    <template v-if="offersInvoice" #details="{ selected }">
                        <CartBillingFields
                            v-if="selected === 'invoice' || billingRefused"
                            v-model:address-line="billingAddressLine"
                            v-model:postal-code="billingPostalCode"
                            v-model:city="billingCity"
                            v-model:country-code="billingCountryCode"
                            v-model:organization-name="billingOrganizationName"
                            v-model:vat-id="billingVatId"
                            :invoice="selected === 'invoice'"
                            :errors="page.props.errors"
                        />
                    </template>
                </PaymentChoiceList>

                <p
                    id="pay-order-agreement-notice"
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
    </div>
</template>

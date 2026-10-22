<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, CreditCard } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { formatMoney } from '@/lib/money';
import {
    deferredSettlementNote,
    orderWithObligationToPay,
    taxNote,
} from '@/lib/purchaseTexts';
import FulfillmentNote from '../../components/FulfillmentNote.vue';
import { consentListSignature } from '../pay/confirmation';
import type { ConfirmationSlot } from '../pay/confirmation';

/**
 * Step two of the cart checkout (ADR-0066 §6.3, D-CPL-07) — the cart's
 * equivalent of `pay/Confirm.vue`, and deliberately its own page rather than
 * a shared one: a cart order names lines the payer assembled and a
 * registration order names one the organizer priced, and the two summaries
 * are not the same thing.
 *
 * What it shares is the rule. The provider was chosen on the cart; the texts
 * listed here are the ones this purchase is under *through that provider*;
 * *Back* returns to the cart and clears both the choice and the acceptance,
 * because a payer may not be held to a list they never saw. The acceptance
 * is cleared in the browser too whenever the list underneath it changes —
 * `pay/confirmation.ts` owns that decision and its tests.
 *
 * A €0 cart (spec §8) arrives with no account: it says "Nothing to pay",
 * still lists and takes the consents, and the button completes the order.
 *
 * No dirty guard (ADR-0038): there is no draft state here, only a tick and a
 * button.
 */
const props = defineProps<{
    summary: {
        currency: string;
        /**
         * The §19 UStG election this step's own calculation resolved
         * (#244) — the page carrying the §312j (3) BGB button may not
         * label a total "incl. VAT" when no VAT is being charged.
         */
        smallBusinessScheme: boolean;
        totalNet: string;
        totalTax: string;
        totalGross: string;
        /** ADR-0079 / spec §11: the list-price total and one row per code. */
        subtotalGross: string;
        coupons: Konventix.Commerce.Data.CartCouponData[];
        droppedCoupons: Konventix.Commerce.Data.DroppedCouponData[];
        lines: { label: string; quantity: number; lineGross: string }[];
        /** F5b (ADR-0087): how the goods reach the buyer; null for none. */
        fulfillment: Konventix.Commerce.Data.FulfillmentData | null;
    };
    account: Konventix.Commerce.Data.CheckoutAccountData | null;
    zeroTotal: boolean;
    consentSlots: ConfirmationSlot[];
    startUrl: string;
    backUrl: string;
}>();

const page = usePage();
const accountError = computed(() => page.props.errors.account);
const consentError = computed(() => page.props.errors.accept_terms);

// #180: a refused account is about the order button, which names it.
const accountField = useFormField('account', { scope: 'cart-confirm' });

const acceptTerms = ref(false);
const placing = ref(false);

const consentRequired = computed(() =>
    props.consentSlots.some((slot) => slot.props.required === true),
);
const canCheckout = computed(() => !consentRequired.value || acceptTerms.value);

watch(
    () => consentListSignature(props.consentSlots),
    () => {
        acceptTerms.value = false;
    },
);

function checkout(): void {
    placing.value = true;
    router.post(
        props.startUrl,
        {
            account: props.account?.id ?? 'none',
            accept_terms: acceptTerms.value,
        },
        {
            // A refused `accept_terms` lands on the consent box.
            onError: () => focusFirstInvalid(),
            onFinish: () => (placing.value = false),
        },
    );
}
</script>

<template>
    <Head :title="$t('Confirm your order')" />

    <div
        class="mx-auto flex w-full max-w-2xl flex-col gap-6 p-6 text-text lg:p-8"
    >
        <Heading as="h1" :title="$t('Confirm your order')" />

        <p
            v-for="dropped in props.summary.droppedCoupons"
            :key="dropped.code"
            role="status"
            class="text-sm text-danger"
        >
            {{
                $t('The code :code was removed: :reason', {
                    code: dropped.code,
                    reason: dropped.reason,
                })
            }}
        </p>

        <Card class="border-border bg-surface">
            <CardHeader>
                <CardTitle>{{ $t('Order summary') }}</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-2 text-sm">
                <div
                    v-for="(line, index) in props.summary.lines"
                    :key="index"
                    class="flex items-start justify-between gap-3"
                >
                    <span class="min-w-0 break-words"
                        >{{ line.quantity }}× {{ line.label }}</span
                    >
                    <span class="shrink-0 tabular-nums">{{
                        formatMoney(line.lineGross, props.summary.currency)
                    }}</span>
                </div>
                <template v-if="props.summary.coupons.length > 0">
                    <div
                        class="mt-2 flex items-baseline justify-between gap-3 border-t border-border pt-2 text-text-muted"
                    >
                        <span>{{ $t('Subtotal') }}</span>
                        <span class="shrink-0 tabular-nums">{{
                            formatMoney(
                                props.summary.subtotalGross,
                                props.summary.currency,
                            )
                        }}</span>
                    </div>
                    <div
                        v-for="coupon in props.summary.coupons"
                        :key="coupon.id"
                        class="flex items-baseline justify-between gap-3 text-text-muted"
                    >
                        <span class="min-w-0 break-all">{{
                            $t('Discount (:code)', { code: coupon.code })
                        }}</span>
                        <span class="shrink-0 tabular-nums">{{
                            '−' +
                            formatMoney(
                                coupon.discountGross,
                                props.summary.currency,
                            )
                        }}</span>
                    </div>
                </template>
                <div
                    class="mt-2 flex items-baseline justify-between gap-3 border-t border-border pt-2 font-semibold"
                >
                    <span>{{ $t('Total') }}</span>
                    <span class="shrink-0 tabular-nums">{{
                        formatMoney(
                            props.summary.totalGross,
                            props.summary.currency,
                        )
                    }}</span>
                </div>
                <p class="text-right text-xs text-text-muted">
                    {{ taxNote('gross', props.summary.smallBusinessScheme) }}
                </p>
                <p class="text-right text-xs text-text-muted">
                    {{
                        $t('includes :amount tax', {
                            amount: formatMoney(
                                props.summary.totalTax,
                                props.summary.currency,
                            ),
                        })
                    }}
                </p>
                <FulfillmentNote
                    v-if="props.summary.fulfillment"
                    class="mt-2 border-t border-border pt-2"
                    :type="props.summary.fulfillment.type"
                    :pickup-point-name="
                        props.summary.fulfillment.pickupPointName
                    "
                    :pickup-address="props.summary.fulfillment.pickupAddress"
                    context="order"
                />
                <p class="mt-2 border-t border-border pt-2">
                    <template v-if="props.zeroTotal">
                        {{ $t('Nothing to pay') }}
                    </template>
                    <template v-else-if="props.account">
                        {{ $t('Paying with') }}
                        <strong>{{ props.account.label }}</strong>
                    </template>
                </p>
                <!-- #619: what paying by invoice means, before the order is placed. -->
                <p
                    v-if="props.account?.provider === 'invoice'"
                    class="text-text-muted"
                    data-test="invoice-note"
                >
                    {{ deferredSettlementNote('invoice') }}
                </p>
            </CardContent>
        </Card>

        <template v-for="slot in props.consentSlots" :key="slot.component">
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-if="resolveRegisteredComponent(slot.component)"
                v-model="acceptTerms"
                v-bind="slot.props"
                :error="consentError"
            />
        </template>

        <div class="flex flex-col items-start gap-2">
            <Button
                :disabled="placing || !canCheckout"
                :aria-describedby="accountField.describedBy(accountError)"
                @click="checkout()"
            >
                <CreditCard v-if="!props.zeroTotal" class="size-4" />
                {{
                    props.zeroTotal
                        ? $t('Complete order')
                        : orderWithObligationToPay()
                }}
            </Button>

            <p
                v-if="!canCheckout"
                role="status"
                class="text-sm text-text-muted"
            >
                {{ $t('Confirm the documents above to place your order.') }}
            </p>

            <InputError :id="accountField.errorId" :message="accountError" />

            <Link
                :href="props.backUrl"
                class="flex items-center gap-1 text-sm underline underline-offset-4"
            >
                <ArrowLeft class="size-4" />
                {{ $t('Back to your cart') }}
            </Link>
        </div>
    </div>
</template>

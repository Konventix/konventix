<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Minus, Plus, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useCountdown, WARNING_SECONDS } from '@/composables/useCountdown';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { formatMoney } from '@/lib/money';
import { fulfilmentNote, taxNote } from '@/lib/purchaseTexts';
import { choose as chooseCartAccount } from '@/routes/commerce/cart';
import {
    destroy as destroyLine,
    update as updateLine,
} from '@/routes/commerce/cart/lines';
import { index as shopIndex } from '@/routes/commerce/shop';
import AgeRestrictionBadge from '../../components/AgeRestrictionBadge.vue';
import CartBillingFields from '../../components/CartBillingFields.vue';
import CartCoupons from '../../components/CartCoupons.vue';
import CartPaymentMethodsProblem from '../../components/CartPaymentMethodsProblem.vue';
import CartRemovedLines from '../../components/CartRemovedLines.vue';
import CartTotals from '../../components/CartTotals.vue';
import FulfillmentNote from '../../components/FulfillmentNote.vue';
import PaymentChoiceList from '../../components/PaymentChoiceList.vue';
import {
    choiceAfterRefusal,
    describedByIds,
    hasBillingErrors,
} from '../../lib/paymentChoice';

/**
 * The person-owned cart (ADR-0047, Task 11): line list with quantity
 * controls and remove, a tax preview of the totals checkout recomputes for
 * real, and one button per offered settlement account — the same pattern
 * `pay/Show.vue` already renders for the direct registration checkout.
 *
 * No dirty guard (ADR-0038): every change here — quantity, remove, add —
 * is its own immediate request with no draft state a navigation could lose.
 *
 * Since ADR-0066 this is **step one of two** (D-CPL-07): the lines, the
 * billing address where the total needs one, and the provider choice — and
 * nothing legal at all. Which texts apply may depend on the provider, so the
 * provider is chosen here and the texts are listed on `cart/Confirm.vue`
 * with the single accept control. Unlike the pay page this step is never
 * skipped: step one here *is* the cart, which the payer has to see whatever
 * the provider situation is — with one method on offer the list is that
 * method as text beside Continue.
 *
 * #219: the trash button is still one click — the operator chose an undo
 * window over a confirmation dialog — and `CartRemovedLines` is that window.
 * A removed registration line leaves the list and the totals but is not
 * cancelled; it waits in `cart.removedLines` until the buyer puts it back or
 * the cart's own hold runs out.
 *
 * ADR-0079: `CartCoupons` (codes, the field, "Available for you") sits
 * between the lines and `CartTotals` (list subtotal, one row per code,
 * total). A €0 cart (`cart.zeroTotal`) is Task 5's.
 *
 * F5a: a product line shows its youth-protection mark, and a line whose
 * pre-order deadline has passed says so (the checkout refuses it, D-COM-33).
 * A **deposit row** (`kind === 'deposit'`, D-COM-26) is the line's Pfand: it
 * has no quantity controls and no remove button — it follows the goods.
 *
 * F5b (ADR-0087): how the goods reach the buyer (`cart.fulfillment`, e.g.
 * the event's pickup point) and, where the checkout would refuse the cart
 * for a fulfillment reason (two kinds of handover, no ticket, no pickup
 * point), that reason — `cart.fulfillmentProblem` — with Continue disabled
 * and described by it. The server refuses regardless.
 *
 * D-COM-38 (ADR-0091 point 4): where the lines' ticket types share no payment
 * method the brand's accounts could carry, `cart.paymentMethodsProblem` names
 * the items and asks for separate checkouts, in its own block
 * (`CartPaymentMethodsProblem`) apart from the account choice.
 *
 * #619: invoice is one of the choices where every line allows it (its id is
 * `invoice`). The billing fields sit in the choice list's `details` slot,
 * after the radios and before Continue: shown where the total needs an
 * address (#4) and whenever invoice is ticked, which needs the full address
 * and may add an organization and a VAT ID.
 */
type CartLine = Konventix.Commerce.Data.CartLineData;
type Cart = Konventix.Commerce.Data.CartData;

const props = defineProps<{
    cart: Cart;
}>();

const page = usePage();
const accountError = computed(() => page.props.errors.account);
const quantityError = computed(() => page.props.errors.quantity);

/**
 * #180: neither refusal has a field of its own. A refused account is about
 * the choice list (on its radios, and on Continue), a refused quantity about
 * the stepper of the line that was changed — both bind the message through
 * `aria-describedby` (`aria-invalid` is not a button state). The billing
 * fields' own errors are wired inside `CartBillingFields`.
 */
const accountField = useFormField('account', { scope: 'cart' });
const fulfillmentProblemId = 'cart-fulfillment-problem';

/** Continue's description: the blocking reason, then the refusal. */
function continueDescribedBy(): string | undefined {
    return describedByIds(
        props.cart.fulfillmentProblem ? fulfillmentProblemId : null,
        accountField.describedBy(accountError.value),
    );
}

/**
 * ADR-0055 point 4: the choice list is described by the deadline above it,
 * the reason a method is missing, and the sentence about what is agreed to
 * next.
 */
const choiceDescribedBy = computed(() =>
    describedByIds(
        props.cart.expiresAt !== null && 'cart-countdown-notice',
        props.cart.transferNotice !== null && 'cart-transfer-notice',
        'cart-agreement-notice',
    ),
);
const cartQuantity = useFormField('quantity', { scope: 'cart' });
const quantityLineId = ref<string | null>(null);

// Only the line currently being changed disables its own controls, so the
// rest of the cart stays usable while one request is in flight.
const busyLineId = ref<string | null>(null);
const startingAccount = ref<string | null>(null);

/**
 * §33 UStDV vs §14 Abs. 4 UStG (#4): `cart.billingAddressRequired` is the
 * same figure `PlaceOrderFromCart::guardBillingAddress()` checks at
 * submit time, so the address fields appear before the payer ever hits a
 * 422 — but the server re-checks against the cart it actually placed, not
 * these fields' mere presence, since the total can still move between
 * this render and the submit. Country defaults to DE: Konventix's release
 * scope is the German market (ADR-0030), and a domestic payer should not
 * have to type it.
 */
const billingAddressLine = ref('');
const billingPostalCode = ref('');
const billingCity = ref('');
const billingCountryCode = ref('DE');
const billingOrganizationName = ref('');
const billingVatId = ref('');

/** #619: the choice list offers invoice — its address is asked in the list. */
const offersInvoice = computed(() =>
    props.cart.accounts.some((account) => account.id === 'invoice'),
);

/**
 * The choice list is where the billing fields live; without one (no
 * account to pay by, a €0 cart) they stand on their own, as before #619.
 * A refused field always renders, on the server as well (#180).
 */
const choiceListShown = computed(
    () => props.cart.accounts.length > 0 && !props.cart.zeroTotal,
);
const billingRefused = computed(() =>
    hasBillingErrors(page.props.errors as Record<string, string | undefined>),
);
const defaultChoice = computed(() =>
    choiceAfterRefusal(
        props.cart.accounts,
        props.cart.defaultChoice,
        billingRefused.value,
        props.cart.billingAddressRequired,
    ),
);

function changeQuantity(line: CartLine, quantity: number): void {
    if (
        quantity < 1 ||
        (line.maxQuantity !== null && quantity > line.maxQuantity)
    ) {
        return;
    }

    busyLineId.value = line.id;
    quantityLineId.value = line.id;
    router.patch(
        updateLine(line.id).url,
        { quantity },
        { preserveScroll: true, onFinish: () => (busyLineId.value = null) },
    );
}

/**
 * Still one click and still a bare `router.delete()` — #219 was not fixed
 * by asking first. The change is behind it: a registration line is
 * soft-removed and nothing is cancelled, and `CartRemovedLines` appears
 * with the way back.
 */
function removeLine(line: CartLine): void {
    busyLineId.value = line.id;
    router.delete(destroyLine(line.id).url, {
        preserveScroll: true,
        onFinish: () => (busyLineId.value = null),
    });
}

function choose(accountId: string): void {
    startingAccount.value = accountId;
    router.post(
        chooseCartAccount().url,
        {
            account: accountId,
            // Empty strings read back as null, not as "present but blank" —
            // `PlaceOrderFromCart::guardBillingAddress()` and
            // `BillingPartyData::hasPostalAddress()` both treat any field
            // still empty as missing (#4).
            billingAddressLine: billingAddressLine.value || null,
            billingPostalCode: billingPostalCode.value || null,
            billingCity: billingCity.value || null,
            billingCountryCode: billingCountryCode.value || null,
            // #619: the invoice's own two fields, sent only with it.
            billingOrganizationName:
                accountId === 'invoice'
                    ? billingOrganizationName.value || null
                    : null,
            billingVatId:
                accountId === 'invoice' ? billingVatId.value || null : null,
        },
        {
            // A refused billing field comes back from `/cart/choose`: the
            // page keeps the ticked method and what was typed, and focus
            // lands on the first refused field.
            preserveState: 'errors',
            onError: () => focusFirstInvalid(),
            onFinish: () => (startingAccount.value = null),
        },
    );
}

/**
 * #182 (WCAG 2.2.1, ADR-0055 point 4): the hold is hard and never extended,
 * so the limit is visible (the `role="timer"` countdown, no live region per
 * tick), announced once two minutes before it ends (one `role="status"`
 * whose text only changes at the threshold), and explained afterwards. The
 * clock starts on mount, so the server render shows a placeholder and
 * hydration cannot mismatch.
 */
const countdown = useCountdown(() => props.cart.expiresAt);
// #182: the sweep may have closed the cart while the buyer was away.
const lapsed = computed(
    () => countdown.expired.value || props.cart.expiredRecently,
);
</script>

<template>
    <Head :title="$t('Your cart')" />

    <div
        class="mx-auto flex w-full max-w-2xl flex-col gap-6 p-6 text-text lg:p-8"
    >
        <Heading as="h1" :title="$t('Your cart')" />

        <CartRemovedLines
            v-if="cart.removedLines.length > 0"
            :lines="cart.removedLines"
        />

        <!--
            The one announcement region of the page: empty until two minutes
            before the end, then the expiry text. Always in the DOM so a
            screen reader registers it before its text appears.
        -->
        <div role="status" class="text-sm">
            <p
                v-if="lapsed"
                class="flex flex-col gap-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 text-text shadow-surfaces-flat"
                data-test="cart-expired"
            >
                <span class="font-medium">
                    {{ $t('Your reservation has expired.') }}
                </span>
                <span class="text-text-muted">
                    {{
                        $t(
                            'The items in your cart were released so others can get them. Add them to your cart again to continue; availability may have changed.',
                        )
                    }}
                </span>
                <Link
                    :href="shopIndex().url"
                    class="w-fit underline underline-offset-4"
                >
                    {{ $t('Browse the shop') }}
                </Link>
            </p>
            <p
                v-else-if="countdown.warning.value"
                class="text-warning"
                data-test="cart-warning"
            >
                {{
                    $t(
                        'Your cart expires in less than :minutes minutes. Finish your purchase to keep your reservation.',
                        { minutes: String(WARNING_SECONDS / 60) },
                    )
                }}
            </p>
        </div>

        <p
            v-if="cart.lines.length === 0 && !lapsed"
            class="text-sm text-text-muted"
        >
            {{ $t('Your cart is empty.') }}
            <Link :href="shopIndex().url" class="underline underline-offset-4">
                {{ $t('Browse the shop') }}
            </Link>
        </p>

        <template v-else-if="!lapsed">
            <p
                v-if="cart.expiresAt !== null"
                id="cart-countdown-notice"
                class="text-sm text-text-muted"
                data-test="cart-countdown"
            >
                {{ $t('Reserved for you for') }}
                <span role="timer" class="font-medium text-text tabular-nums">{{
                    countdown.display.value
                }}</span>
                {{ $t('The reservation cannot be extended.') }}
            </p>

            <ul class="flex flex-col gap-3">
                <li
                    v-for="line in cart.lines"
                    :key="line.id"
                    class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat sm:flex-row sm:items-center sm:justify-between"
                    :class="line.kind === 'deposit' && 'ml-4 py-3'"
                    :data-test="
                        line.kind === 'deposit'
                            ? 'cart-deposit-line'
                            : 'cart-line'
                    "
                >
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <Link
                            v-if="line.url"
                            :href="line.url"
                            class="font-medium break-words text-text underline-offset-4 hover:underline"
                        >
                            {{ line.label }}
                        </Link>
                        <span v-else class="font-medium text-text">{{
                            line.label
                        }}</span>
                        <span
                            v-if="
                                line.ageRestriction &&
                                line.ageRestriction !== 'none'
                            "
                            class="flex flex-wrap items-center gap-2 text-sm text-text-muted"
                        >
                            <AgeRestrictionBadge
                                :restriction="line.ageRestriction"
                            />
                            {{
                                $t(
                                    'Youth protection: the goods are handed over to people of this age only.',
                                )
                            }}
                        </span>
                        <span
                            v-if="line.preOrderClosed"
                            class="text-sm font-medium text-danger"
                            role="alert"
                            data-test="pre-order-closed"
                        >
                            {{
                                $t(
                                    'The pre-order deadline for this item has passed. Remove it to continue.',
                                )
                            }}
                        </span>
                        <span class="text-sm text-text-muted">
                            {{
                                $t(':amount each', {
                                    amount: formatMoney(
                                        line.unitAmountGross,
                                        cart.currency,
                                    ),
                                })
                            }}
                            {{ taxNote('gross', cart.smallBusinessScheme) }}
                        </span>
                    </div>

                    <div
                        class="flex items-center justify-between gap-3 sm:justify-end"
                    >
                        <div
                            v-if="line.canChangeQuantity"
                            class="flex items-center gap-1"
                        >
                            <button
                                type="button"
                                class="inline-flex size-9 items-center justify-center rounded-controls edge-controls border-border text-text-muted shadow-controls-flat transition hover:bg-surface-muted hover:text-text disabled:pointer-events-none disabled:opacity-50 sm:size-7"
                                :disabled="
                                    busyLineId === line.id || line.quantity <= 1
                                "
                                :aria-describedby="
                                    cartQuantity.describedBy(
                                        quantityLineId === line.id
                                            ? quantityError
                                            : null,
                                    )
                                "
                                :aria-label="
                                    $t('Decrease quantity of :item', {
                                        item: line.label,
                                    })
                                "
                                @click="changeQuantity(line, line.quantity - 1)"
                            >
                                <Minus class="size-3" />
                            </button>
                            <span
                                class="w-6 text-center text-sm tabular-nums"
                                aria-live="polite"
                            >
                                {{ line.quantity }}
                            </span>
                            <button
                                type="button"
                                class="inline-flex size-9 items-center justify-center rounded-controls edge-controls border-border text-text-muted shadow-controls-flat transition hover:bg-surface-muted hover:text-text disabled:pointer-events-none disabled:opacity-50 sm:size-7"
                                :disabled="
                                    busyLineId === line.id ||
                                    (line.maxQuantity !== null &&
                                        line.quantity >= line.maxQuantity)
                                "
                                :aria-describedby="
                                    cartQuantity.describedBy(
                                        quantityLineId === line.id
                                            ? quantityError
                                            : null,
                                    )
                                "
                                :aria-label="
                                    $t('Increase quantity of :item', {
                                        item: line.label,
                                    })
                                "
                                @click="changeQuantity(line, line.quantity + 1)"
                            >
                                <Plus class="size-3" />
                            </button>
                        </div>
                        <span v-else class="text-sm text-text-muted">
                            {{
                                $t('Qty :quantity', {
                                    quantity: String(line.quantity),
                                })
                            }}
                        </span>

                        <span
                            class="ml-auto shrink-0 text-right text-sm font-medium text-text tabular-nums sm:ml-0 sm:w-20"
                        >
                            {{ formatMoney(line.lineGross, cart.currency) }}
                        </span>

                        <button
                            v-if="line.kind !== 'deposit'"
                            type="button"
                            class="inline-flex size-9 shrink-0 items-center justify-center rounded-controls text-text-muted transition hover:bg-danger/10 hover:text-danger disabled:pointer-events-none disabled:opacity-50 sm:size-8"
                            :disabled="busyLineId === line.id"
                            :aria-label="
                                $t('Remove :item from your cart', {
                                    item: line.label,
                                })
                            "
                            @click="removeLine(line)"
                        >
                            <Trash2 class="size-4" />
                        </button>
                        <!-- Keeps the amounts of a deposit row in their column. -->
                        <span
                            v-else
                            class="hidden size-8 shrink-0 sm:block"
                            aria-hidden="true"
                        />
                    </div>
                </li>
            </ul>

            <InputError :id="cartQuantity.errorId" :message="quantityError" />

            <CartCoupons
                :coupons="cart.coupons"
                :available-coupons="cart.availableCoupons"
                :dropped-coupons="cart.droppedCoupons"
                :accepts-codes="cart.acceptsCodes"
                :currency="cart.currency"
            />

            <CartTotals
                :subtotal-gross="cart.subtotalGross"
                :coupons="cart.coupons"
                :total-tax="cart.totalTax"
                :total-gross="cart.totalGross"
                :currency="cart.currency"
                :small-business-scheme="cart.smallBusinessScheme"
            />

            <!--
                #4: without a choice list (no account to pay by) the address
                the total needs still stands here, and so does any refused
                billing field — the server render included (#180).
            -->
            <CartBillingFields
                v-if="
                    !choiceListShown &&
                    (cart.billingAddressRequired || billingRefused)
                "
                v-model:address-line="billingAddressLine"
                v-model:postal-code="billingPostalCode"
                v-model:city="billingCity"
                v-model:country-code="billingCountryCode"
                :errors="page.props.errors"
            />

            <FulfillmentNote
                v-if="cart.fulfillment"
                :type="cart.fulfillment.type"
                :pickup-point-name="cart.fulfillment.pickupPointName"
                :pickup-address="cart.fulfillment.pickupAddress"
                context="order"
            />

            <p
                v-if="cart.fulfillmentProblem"
                :id="fulfillmentProblemId"
                class="rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 text-sm font-medium text-danger shadow-surfaces-flat"
                role="alert"
                data-test="fulfillment-problem"
            >
                {{ cart.fulfillmentProblem }}
                <Link
                    v-if="cart.fulfillmentProblemUrl"
                    :href="cart.fulfillmentProblemUrl"
                    class="ml-1 underline underline-offset-4"
                    data-test="fulfillment-problem-link"
                >
                    {{ $t('Open My tickets') }}
                </Link>
            </p>

            <!--
                D-COM-35: a bank transfer withheld because the goods are
                collected at the event too soon for one is said, not just
                missing from the buttons below.
            -->
            <p
                v-if="cart.transferNotice"
                id="cart-transfer-notice"
                class="text-sm text-text-muted"
                data-test="transfer-notice"
            >
                {{ cart.transferNotice }}
            </p>

            <!--
                D-COM-38: lines whose ticket types share no payment method
                are refused with a sentence naming the items, in place of the
                "no way to pay" note below (the brand does have accounts).
            -->
            <CartPaymentMethodsProblem
                v-if="cart.paymentMethodsProblem"
                :message="cart.paymentMethodsProblem"
            />

            <!--
                #75: how and when what was bought arrives has to be stated
                before the order is placed, not only in the confirmation.
            -->
            <p v-else class="text-sm text-text-muted">
                {{ fulfilmentNote(cart.accounts.length > 0 || cart.zeroTotal) }}
            </p>

            <div v-if="choiceListShown" class="flex flex-col items-start gap-2">
                <PaymentChoiceList
                    :accounts="cart.accounts"
                    :default-choice="defaultChoice"
                    :continue-label="$t('Continue')"
                    :described-by="choiceDescribedBy"
                    :continue-described-by="continueDescribedBy()"
                    :member-attrs="accountField.memberAttrs(accountError)"
                    :disabled="cart.fulfillmentProblem !== null"
                    :busy="startingAccount !== null"
                    @continue="choose"
                >
                    <!--
                        #4: German VAT law (§14 Abs. 4 UStG) needs a postal
                        address on the invoice above the §33 UStDV
                        small-amount ceiling — asked for here, before the
                        order is placed, rather than only after checkout
                        refuses it (`billingAddressRequired` mirrors
                        `PlaceOrderFromCart::guardBillingAddress()`'s own
                        check). #619: paying by invoice needs it whatever
                        the total.
                    -->
                    <template
                        v-if="
                            cart.billingAddressRequired ||
                            offersInvoice ||
                            billingRefused
                        "
                        #details="{ selected }"
                    >
                        <CartBillingFields
                            v-if="
                                cart.billingAddressRequired ||
                                selected === 'invoice' ||
                                billingRefused
                            "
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
                    id="cart-agreement-notice"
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

            <!--
                Spec §8: a cart a coupon took to €0 has nothing to pay and
                picks no provider; the confirmation step still lists the
                texts and takes the one accept control.
            -->
            <div v-if="cart.zeroTotal" class="flex flex-col items-start gap-2">
                <Button
                    :disabled="
                        startingAccount === 'none' ||
                        cart.fulfillmentProblem !== null
                    "
                    :aria-describedby="continueDescribedBy()"
                    @click="choose('none')"
                >
                    {{ $t('Continue — no payment needed') }}
                </Button>

                <InputError
                    :id="accountField.errorId"
                    :message="accountError"
                />
            </div>
        </template>
    </div>
</template>

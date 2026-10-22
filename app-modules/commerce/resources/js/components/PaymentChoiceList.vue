<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    describedByIds,
    initialChoice,
    paymentMethodIcon,
} from '../lib/paymentChoice';

/**
 * Step one of the checkout (ADR-0091 point 3, D-COM-37, D-CPL-07): the
 * payment methods on offer as one choice list with the default ticked in
 * advance and one Continue, where each account used to be a button of its
 * own. Shared by the cart and both pay pages.
 *
 * A `fieldset` with a `legend`; one native radio per method, so the arrow
 * keys move and select inside the group, the space bar selects, Tab leaves
 * for Continue and Enter submits (WCAG 2.1.1). Every row is the method's
 * word beside its icon, and the ticked one is a filled radio as well as a
 * stronger border — the state is never carried by colour alone (1.4.1). The
 * deadline and the status of the order are described to the group by
 * `describedBy`, which the page builds from the ids of the texts it shows.
 *
 * **One method on offer is no choice**: the pay pages skip step one for it
 * on the server, and the cart — whose step one is the basket — shows it as
 * text beside Continue instead of a one-radio group.
 *
 * The component posts nothing. Continue emits the ticked account id and the
 * page sends it, with whatever else its step carries (the cart's billing
 * address). A refusal about the list is the page's `InputError`, linked to
 * the radios through `memberAttrs` (`useFormField('account')`, #180).
 *
 * **The `details` slot** (#619) sits between the list and Continue and is
 * handed the ticked method: the page puts there what the choice asks for —
 * the billing address an invoice needs — so it appears right after the radio
 * that asked for it and before Continue in the tab order. With details on the
 * page, a single method stacks its text, the details and Continue instead of
 * putting Continue beside the text.
 */
type Account = Konventix.Commerce.Data.CheckoutAccountData;

const props = defineProps<{
    accounts: Account[];
    /** The account id the server ticks in advance (`DefaultPaymentMethod`). */
    defaultChoice: string | null;
    /** The Continue button's words. */
    continueLabel: string;
    /** Deadline and status texts the whole list is described by. */
    describedBy?: string;
    /** What the Continue button is described by (a blocking reason, an error). */
    continueDescribedBy?: string;
    /** `useFormField('account').memberAttrs(error)`: the refusal, on each radio. */
    memberAttrs?: Record<string, string | undefined>;
    /** Continue cannot be pressed (a fulfillment problem blocks the checkout). */
    disabled?: boolean;
    /** A request is in flight. */
    busy?: boolean;
}>();

const emit = defineEmits<{
    continue: [choice: string];
}>();

const selected = ref<string | null>(
    initialChoice(props.accounts, props.defaultChoice),
);

// A reload that changes the offer (an account disconnected, a line removed)
// must not leave the ticked radio on a method that is gone.
watch(
    () => [props.accounts.map((account) => account.id), props.defaultChoice],
    () => {
        if (!props.accounts.some((account) => account.id === selected.value)) {
            selected.value = initialChoice(props.accounts, props.defaultChoice);
        }
    },
);

const single = computed(() =>
    props.accounts.length === 1 ? props.accounts[0] : null,
);

// A group is described by its fieldset; the single method has no group, so
// Continue carries the deadline and the status as well.
const continueDescription = computed(() =>
    single.value === null
        ? props.continueDescribedBy
        : describedByIds(props.describedBy, props.continueDescribedBy),
);

function submit(): void {
    if (selected.value !== null && !props.disabled && !props.busy) {
        emit('continue', selected.value);
    }
}
</script>

<template>
    <form
        class="flex w-full flex-col items-start gap-3"
        :class="
            single !== null &&
            $slots.details === undefined &&
            'sm:flex-row sm:items-center'
        "
        novalidate
        data-test="payment-choice"
        @submit.prevent="submit"
    >
        <fieldset
            v-if="single === null"
            class="flex w-full flex-col gap-2"
            :aria-describedby="describedBy"
        >
            <legend class="mb-1 text-sm font-medium text-text">
                {{ $t('How do you want to pay?') }}
            </legend>

            <label
                v-for="account in accounts"
                :key="account.id"
                class="flex cursor-pointer items-center gap-3 rounded-controls edge-controls border-border bg-surface-raised p-3 text-sm text-text shadow-controls-flat has-checked:border-accent has-checked:bg-surface-muted has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                :data-checked="selected === account.id ? 'true' : undefined"
                data-test="payment-choice-option"
            >
                <input
                    v-model="selected"
                    type="radio"
                    name="payment-method"
                    :value="account.id"
                    class="size-4 shrink-0 accent-accent"
                    v-bind="memberAttrs"
                />
                <component
                    :is="paymentMethodIcon(account.provider)"
                    class="size-4 shrink-0"
                    aria-hidden="true"
                />
                <span class="min-w-0 break-words">{{ account.label }}</span>
            </label>
        </fieldset>

        <p
            v-else
            class="flex items-center gap-2 text-sm text-text"
            data-test="payment-choice-single"
        >
            <component
                :is="paymentMethodIcon(single.provider)"
                class="size-4 shrink-0"
                aria-hidden="true"
            />
            {{ $t('Payment method: :method', { method: single.label }) }}
        </p>

        <slot name="details" :selected="selected" />

        <Button
            type="submit"
            :disabled="selected === null || disabled || busy"
            :aria-describedby="continueDescription"
            data-test="payment-choice-continue"
        >
            {{ continueLabel }}
        </Button>
    </form>
</template>

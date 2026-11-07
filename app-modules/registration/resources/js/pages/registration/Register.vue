<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import RegistrationController from '@/actions/Konventix/Registration/Http/Controllers/RegistrationController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import OfferPrice from '../../components/OfferPrice.vue';
import RegistrationBillingFields from '../../components/RegistrationBillingFields.vue';
import RegistrationEntryConditions from '../../components/RegistrationEntryConditions.vue';

/**
 * Props are `Konventix\Registration\Data\RegistrationFormData` (ADR-0009) —
 * the single source for what this page is allowed to know about the offer
 * it renders — spread by the controller beside the invitation token.
 *
 * Written out rather than referenced as
 * `Konventix.Registration.Data.RegistrationFormData`: `defineProps<T>()` is
 * compiled by `@vue/compiler-sfc`, which resolves the *root* props type on
 * its own and cannot see an ambient global namespace — the build fails with
 * "Unresolvable type reference". The generated type is usable one level
 * down (see the type editor's `type:` prop), never as the root.
 *
 * #234: this is the page where the consumer concludes the contract, so the
 * amount beside the button is the end price PAngV (#3) means — rendered by
 * `OfferPrice`, the same component and the same wording the landing page
 * and `/shop` use. It printed a hardcoded "… € net" before, whatever the
 * type declared.
 */
const props = defineProps<{
    registrationTypeId: Konventix.Registration.Data.RegistrationFormData['registrationTypeId'];
    eventId: Konventix.Registration.Data.RegistrationFormData['eventId'];
    name: Konventix.Registration.Data.RegistrationFormData['name'];
    settlement: Konventix.Registration.Data.RegistrationFormData['settlement'];
    confirmationGate: Konventix.Registration.Data.RegistrationFormData['confirmationGate'];
    price: Konventix.Registration.Data.RegistrationFormData['price'];
    endPrice: Konventix.Registration.Data.RegistrationFormData['endPrice'];
    termsDays: Konventix.Registration.Data.RegistrationFormData['termsDays'];
    maxQuantity: Konventix.Registration.Data.RegistrationFormData['maxQuantity'];
    entryConditions: Konventix.Registration.Data.RegistrationFormData['entryConditions'];
    alternativeRegistrationTypeId: Konventix.Registration.Data.RegistrationFormData['alternativeRegistrationTypeId'];
    alternativeRegistrationTypeName: Konventix.Registration.Data.RegistrationFormData['alternativeRegistrationTypeName'];
    /**
     * A row ticket with no completely empty fitting row left (#612): the
     * form says so and offers no submission.
     */
    rowSoldOut: Konventix.Registration.Data.RegistrationFormData['rowSoldOut'];
    /**
     * Compliance's contributions to this page's own `registration.consent`
     * slot (ADR-0066 §6.2, §7.1) — the legal texts this registration is
     * under. Rendered by component name, never by import: the page does not
     * know which module answered, and Registration never learns that a
     * policy exists (ADR-0004).
     */
    consentSlots: Konventix.Platform.Data.SlotEntryData[];
    /**
     * Commerce's contributions to this page's own `registration.coupons`
     * slot (coupons spec §6): the code field for an invoice-settled type.
     * Rendered by component name; the page never learns what a coupon is.
     */
    couponSlots: Konventix.Platform.Data.SlotEntryData[];
}>();
const page = usePage();

/** Invoice settlement legally needs the recipient's postal address. */
const needsBillingAddress = props.settlement === 'invoice';

/**
 * The quantity control exists only where there is a choice to make (Task
 * 19): `maxQuantity` is already `min(type cap, remaining quota)` and a
 * ceiling of one means the type never opted into multiple units — the form
 * then sends nothing and the Data object's default of one applies.
 */
const offersQuantity = props.maxQuantity > 1;

/**
 * #180: the hint stays named while an error shows — hint first, then the
 * refusal — where the hand-wired version swapped one for the other.
 */
const quantity = useFormField('quantity', { hint: true });

/**
 * Whether every entry condition this type demands has been declared
 * (ADR-0066 §6.2) — owned by `RegistrationEntryConditions`, which holds the
 * boxes. A type that demands nothing starts satisfied and the form behaves
 * exactly as it did before the feature existed.
 */
const conditionsSatisfied = ref(props.entryConditions.length === 0);

/**
 * The one declaration the legal texts ask for (D-CPL-08), posted as
 * `acceptedLegalTexts` through a hidden field: the contribution's control is
 * a component with a `v-model`, and Inertia's `<Form>` reads the DOM.
 *
 * `required` on a contribution is what decides whether a tick is owed at
 * all; a page under information-only texts, or under none, submits exactly
 * as it did before this feature. `SubmitRegistration::guardLegalTexts()`
 * asks the same question again under lock.
 */
const acceptedLegalTexts = ref(false);
const consentRequired = props.consentSlots.some(
    (slot) => slot.props.required === true,
);
</script>

<template>
    <Head :title="$t('Register — :name', { name: props.name })" />

    <div
        class="mx-auto flex min-h-svh max-w-lg flex-col justify-center gap-6 px-4 py-12"
    >
        <Card class="border-border bg-surface">
            <CardContent class="space-y-6 pt-6">
                <Heading
                    as="h1"
                    :title="props.name"
                    :description="
                        $t(
                            'Complete the form below to submit your registration.',
                        )
                    "
                />

                <Form
                    v-bind="
                        RegistrationController.store.form({
                            event_ulid: props.eventId,
                            type: props.registrationTypeId,
                        })
                    "
                    class="space-y-6"
                    novalidate
                    v-slot="{ errors, processing }"
                    @error="focusFirstInvalid()"
                >
                    <!--
                        #218: a refusal that belongs to no single input — the
                        type's sale has not opened, or has closed since this
                        page was loaded. It leads the form and announces
                        itself, because nothing the visitor could retype
                        would fix it (ADR-0055).
                    -->
                    <div
                        v-if="errors.registrationType"
                        role="alert"
                        class="rounded-surfaces-inset edge-surfaces border-danger/30 bg-danger/10 p-3 text-sm text-text"
                    >
                        {{ errors.registrationType }}
                    </div>

                    <!--
                        #612: a row ticket has no number to choose, so its
                        refusals — no row free any more, or a row that could
                        not be reserved this instant — lead the form like the
                        sale-window refusal above.
                    -->
                    <div
                        v-if="!offersQuantity && errors.quantity"
                        role="alert"
                        class="rounded-surfaces-inset edge-surfaces border-danger/30 bg-danger/10 p-3 text-sm text-text"
                        data-test="row-ticket-refusal"
                    >
                        {{ errors.quantity }}
                    </div>
                    <p
                        v-else-if="props.rowSoldOut"
                        role="status"
                        class="rounded-surfaces-inset edge-surfaces border-border bg-surface-muted p-3 text-sm text-text"
                        data-test="row-ticket-sold-out"
                    >
                        {{ $t('No row for this ticket is free any more.') }}
                    </p>

                    <div v-if="offersQuantity" class="grid gap-2">
                        <Label :for="quantity.id">{{ $t('How many?') }}</Label>
                        <Input
                            v-bind="quantity.inputAttrs(errors.quantity)"
                            name="quantity"
                            type="number"
                            inputmode="numeric"
                            min="1"
                            :max="props.maxQuantity"
                            :default-value="1"
                            class="max-w-24"
                        />
                        <p
                            :id="quantity.hintId"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t('Up to :max per registration.', {
                                    max: String(props.maxQuantity),
                                })
                            }}
                        </p>
                        <InputError
                            :id="quantity.errorId"
                            :message="errors.quantity"
                        />
                    </div>

                    <RegistrationBillingFields
                        :needs-billing-address="needsBillingAddress"
                        :errors="errors"
                    />

                    <template
                        v-for="slot in props.couponSlots"
                        :key="slot.component"
                    >
                        <component
                            :is="resolveRegisteredComponent(slot.component)"
                            v-if="resolveRegisteredComponent(slot.component)"
                            v-bind="slot.props"
                            :errors="errors"
                        />
                    </template>

                    <RegistrationEntryConditions
                        v-if="props.entryConditions.length > 0"
                        :conditions="props.entryConditions"
                        :event-id="props.eventId"
                        :alternative-registration-type-id="
                            props.alternativeRegistrationTypeId
                        "
                        :alternative-registration-type-name="
                            props.alternativeRegistrationTypeName
                        "
                        :errors="errors"
                        @update:satisfied="
                            (value: boolean) => (conditionsSatisfied = value)
                        "
                    />

                    <template
                        v-for="slot in props.consentSlots"
                        :key="slot.component"
                    >
                        <component
                            :is="resolveRegisteredComponent(slot.component)"
                            v-if="resolveRegisteredComponent(slot.component)"
                            v-model="acceptedLegalTexts"
                            v-bind="slot.props"
                            :error="errors.acceptedLegalTexts"
                        />
                    </template>

                    <input
                        type="hidden"
                        name="acceptedLegalTexts"
                        :value="acceptedLegalTexts ? '1' : '0'"
                    />

                    <p class="text-sm text-text-muted" data-test="hold-hint">
                        {{
                            $t(
                                'Reserved for :minutes minutes once in your cart.',
                                {
                                    minutes: String(
                                        page.props.cart.holdMinutes,
                                    ),
                                },
                            )
                        }}
                    </p>

                    <div
                        class="flex flex-wrap items-center gap-4 border-t border-border pt-4"
                    >
                        <Button
                            :disabled="
                                processing ||
                                props.rowSoldOut ||
                                !conditionsSatisfied ||
                                (consentRequired && !acceptedLegalTexts)
                            "
                            data-test="submit-registration-button"
                        >
                            {{ $t('Submit registration') }}
                        </Button>
                        <p class="text-sm text-text-muted">
                            <template v-if="props.settlement === 'free'">{{
                                $t('This registration is free.')
                            }}</template>
                            <template v-else-if="props.price !== null">
                                <OfferPrice
                                    :price="props.price"
                                    :end-price="props.endPrice"
                                />
                                <template v-if="props.settlement === 'invoice'">
                                    {{
                                        $tChoice(
                                            '{1} — invoiced, payable within :count day.|[0,*] — invoiced, payable within :count days.',
                                            props.termsDays,
                                        )
                                    }}
                                </template>
                                <template v-else>.</template>
                            </template>
                        </p>
                    </div>
                </Form>
            </CardContent>
        </Card>
    </div>
</template>

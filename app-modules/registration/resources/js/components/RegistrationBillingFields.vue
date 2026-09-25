<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormField } from '@/composables/useFormField';

/**
 * The billing party block of the public registration form.
 *
 * Extracted from `pages/registration/Register.vue` for the reason
 * `RegistrationEntryConditions.vue` was: the page is held under the ~300-line
 * limit CLAUDE_extra sets, and this is a self-contained section — plain
 * name-carrying inputs Inertia's `<Form>` reads straight out of the DOM, so
 * it holds no state of its own and posts exactly what the page posted before.
 *
 * The postal fields appear only for an invoice-settled type: a legally valid
 * German invoice needs the recipient's address, and
 * `SubmitRegistration::guardBillingParty()` enforces the same set per type
 * under lock, because a hidden field is never the guard.
 *
 * Each field takes its id, its error id and its `aria-invalid` /
 * `aria-describedby` pair from `useFormField` under its posted name (#180),
 * so the ids are the names the server refuses on.
 */
const props = defineProps<{
    /** Invoice settlement legally needs the recipient's postal address. */
    needsBillingAddress: boolean;
    errors: Record<string, string>;
}>();

const fields = {
    organizationName: useFormField('organizationName'),
    billingRecipientName: useFormField('billingRecipientName'),
    billingEmail: useFormField('billingEmail'),
    billingAddressLine: useFormField('billingAddressLine'),
    billingPostalCode: useFormField('billingPostalCode'),
    billingCity: useFormField('billingCity'),
    billingCountryCode: useFormField('billingCountryCode'),
    billingVatId: useFormField('billingVatId'),
};
</script>

<template>
    <div class="grid gap-6">
        <div class="grid gap-2">
            <Label :for="fields.organizationName.id">{{
                $t('Organization (optional)')
            }}</Label>
            <Input
                v-bind="
                    fields.organizationName.inputAttrs(
                        props.errors.organizationName,
                    )
                "
                name="organizationName"
                autocomplete="organization"
                :placeholder="$t('Company or organization name')"
            />
            <InputError
                :id="fields.organizationName.errorId"
                :message="props.errors.organizationName"
            />
        </div>

        <div class="grid gap-2">
            <Label :for="fields.billingRecipientName.id">{{
                $t('Billing recipient (optional)')
            }}</Label>
            <Input
                v-bind="
                    fields.billingRecipientName.inputAttrs(
                        props.errors.billingRecipientName,
                    )
                "
                name="billingRecipientName"
                autocomplete="name"
                :placeholder="$t('Who should the invoice be addressed to')"
            />
            <InputError
                :id="fields.billingRecipientName.errorId"
                :message="props.errors.billingRecipientName"
            />
        </div>

        <div class="grid gap-2">
            <Label :for="fields.billingEmail.id">{{
                props.needsBillingAddress
                    ? $t('Billing email')
                    : $t('Billing email (optional)')
            }}</Label>
            <Input
                v-bind="
                    fields.billingEmail.inputAttrs(props.errors.billingEmail)
                "
                type="email"
                name="billingEmail"
                autocomplete="email"
                :placeholder="'billing@example.com'"
            />
            <InputError
                :id="fields.billingEmail.errorId"
                :message="props.errors.billingEmail"
            />
        </div>

        <template v-if="props.needsBillingAddress">
            <div class="grid gap-2">
                <Label :for="fields.billingAddressLine.id">{{
                    $t('Street and number')
                }}</Label>
                <Input
                    v-bind="
                        fields.billingAddressLine.inputAttrs(
                            props.errors.billingAddressLine,
                        )
                    "
                    name="billingAddressLine"
                    autocomplete="street-address"
                />
                <InputError
                    :id="fields.billingAddressLine.errorId"
                    :message="props.errors.billingAddressLine"
                />
            </div>

            <div class="grid grid-cols-3 gap-2">
                <div class="grid gap-2">
                    <Label :for="fields.billingPostalCode.id">{{
                        $t('Postal code')
                    }}</Label>
                    <Input
                        v-bind="
                            fields.billingPostalCode.inputAttrs(
                                props.errors.billingPostalCode,
                            )
                        "
                        name="billingPostalCode"
                        autocomplete="postal-code"
                    />
                    <InputError
                        :id="fields.billingPostalCode.errorId"
                        :message="props.errors.billingPostalCode"
                    />
                </div>
                <div class="col-span-2 grid gap-2">
                    <Label :for="fields.billingCity.id">{{ $t('City') }}</Label>
                    <Input
                        v-bind="
                            fields.billingCity.inputAttrs(
                                props.errors.billingCity,
                            )
                        "
                        name="billingCity"
                        autocomplete="address-level2"
                    />
                    <InputError
                        :id="fields.billingCity.errorId"
                        :message="props.errors.billingCity"
                    />
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div class="grid gap-2">
                    <Label :for="fields.billingCountryCode.id">{{
                        $t('Country code')
                    }}</Label>
                    <Input
                        v-bind="
                            fields.billingCountryCode.inputAttrs(
                                props.errors.billingCountryCode,
                            )
                        "
                        name="billingCountryCode"
                        autocomplete="country"
                        :placeholder="'DE'"
                        maxlength="2"
                    />
                    <InputError
                        :id="fields.billingCountryCode.errorId"
                        :message="props.errors.billingCountryCode"
                    />
                </div>
                <div class="grid gap-2">
                    <Label :for="fields.billingVatId.id">{{
                        $t('VAT ID (optional)')
                    }}</Label>
                    <Input
                        v-bind="
                            fields.billingVatId.inputAttrs(
                                props.errors.billingVatId,
                            )
                        "
                        name="billingVatId"
                        :placeholder="'DE123456789'"
                    />
                    <InputError
                        :id="fields.billingVatId.errorId"
                        :message="props.errors.billingVatId"
                    />
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormField } from '@/composables/useFormField';

/**
 * The billing-address block of the cart page's step one (#4).
 *
 * §14 Abs. 4 UStG needs the recipient's postal address on the invoice above
 * §33 UStDV's small-amount ceiling, so the cart asks for it before the order
 * is placed rather than after checkout refuses it. The authoritative check
 * stays server-side in `PlaceOrderFromCart::guardBillingAddress()` — the
 * total can still move between this render and the submit.
 *
 * Extracted from `pages/cart/Show.vue` when #219's undo banner arrived, for
 * the reason `RegistrationBillingFields.vue` was extracted from the register
 * form: the page is held under the ~300-line limit CLAUDE_extra sets
 * (`.ai/rules/pages.md`) and this is a self-contained block. Unlike that one
 * it is `v-model`-bound rather than name-carrying, because the cart submits
 * through `router.post()` and not an Inertia `<Form>` — the four values live
 * on the page, which is what sends them.
 *
 * Each error is linked to its field with `aria-invalid` +
 * `aria-describedby` through `useFormField` under the posted name (ADR-0055,
 * #180, `.ai/rules/js.md`): this is the public purchase flow, where an
 * unlinked error is the thing the rule exists for. The page's `choose()`
 * moves focus to the first refused field when `/cart/choose` sends them back.
 *
 * **Paying by invoice** (#619, ADR-0091 point 2): `invoice` asks for the
 * address whatever the total, says why, and adds two optional fields the
 * Rechnung addresses — an organisation and a VAT id. The pay page of an
 * existing order uses the block for the same case.
 */
const addressLine = defineModel<string>('addressLine', { required: true });
const postalCode = defineModel<string>('postalCode', { required: true });
const city = defineModel<string>('city', { required: true });
const countryCode = defineModel<string>('countryCode', { required: true });
const organizationName = defineModel<string>('organizationName', {
    default: '',
});
const vatId = defineModel<string>('vatId', { default: '' });

defineProps<{
    errors: Record<string, string>;
    /** The invoice was chosen: the address is required, two fields more. */
    invoice?: boolean;
}>();

const fields = {
    billingOrganizationName: useFormField('billingOrganizationName'),
    billingAddressLine: useFormField('billingAddressLine'),
    billingPostalCode: useFormField('billingPostalCode'),
    billingCity: useFormField('billingCity'),
    billingCountryCode: useFormField('billingCountryCode'),
    billingVatId: useFormField('billingVatId'),
};
</script>

<template>
    <div
        class="flex w-full flex-col gap-4 border-t border-border pt-4"
        data-test="billing-fields"
    >
        <p v-if="invoice" class="text-sm text-text-muted">
            {{
                $t(
                    'Paying by invoice needs your full billing address; an organization and a VAT ID are optional.',
                )
            }}
        </p>
        <p v-else class="text-sm text-text-muted">
            {{ $t('Orders over 250 € need a billing address on the invoice.') }}
        </p>
        <div v-if="invoice" class="grid gap-2">
            <Label :for="fields.billingOrganizationName.id">{{
                $t('Organization (optional)')
            }}</Label>
            <Input
                v-bind="
                    fields.billingOrganizationName.inputAttrs(
                        errors.billingOrganizationName,
                    )
                "
                v-model="organizationName"
                autocomplete="organization"
            />
            <InputError
                :id="fields.billingOrganizationName.errorId"
                :message="errors.billingOrganizationName"
            />
        </div>
        <div class="grid gap-2">
            <Label :for="fields.billingAddressLine.id">{{
                $t('Street and number')
            }}</Label>
            <Input
                v-bind="
                    fields.billingAddressLine.inputAttrs(
                        errors.billingAddressLine,
                    )
                "
                v-model="addressLine"
                autocomplete="street-address"
            />
            <InputError
                :id="fields.billingAddressLine.errorId"
                :message="errors.billingAddressLine"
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
                            errors.billingPostalCode,
                        )
                    "
                    v-model="postalCode"
                    autocomplete="postal-code"
                />
                <InputError
                    :id="fields.billingPostalCode.errorId"
                    :message="errors.billingPostalCode"
                />
            </div>
            <div class="col-span-2 grid gap-2">
                <Label :for="fields.billingCity.id">{{ $t('City') }}</Label>
                <Input
                    v-bind="fields.billingCity.inputAttrs(errors.billingCity)"
                    v-model="city"
                    autocomplete="address-level2"
                />
                <InputError
                    :id="fields.billingCity.errorId"
                    :message="errors.billingCity"
                />
            </div>
        </div>
        <div class="grid gap-2">
            <Label :for="fields.billingCountryCode.id">{{
                $t('Country code')
            }}</Label>
            <Input
                v-bind="
                    fields.billingCountryCode.inputAttrs(
                        errors.billingCountryCode,
                    )
                "
                v-model="countryCode"
                autocomplete="country"
                maxlength="2"
                class="max-w-24 uppercase"
            />
            <InputError
                :id="fields.billingCountryCode.errorId"
                :message="errors.billingCountryCode"
            />
        </div>
        <div v-if="invoice" class="grid gap-2">
            <Label :for="fields.billingVatId.id">{{
                $t('VAT ID (optional)')
            }}</Label>
            <Input
                v-bind="fields.billingVatId.inputAttrs(errors.billingVatId)"
                v-model="vatId"
                maxlength="32"
                class="max-w-64 uppercase"
            />
            <InputError
                :id="fields.billingVatId.errorId"
                :message="errors.billingVatId"
            />
        </div>
    </div>
</template>

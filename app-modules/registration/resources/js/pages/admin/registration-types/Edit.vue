<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { focusFirstInvalid } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import {
    index as typesIndex,
    update as updateType,
} from '@/routes/admin/registration-types';
import RegistrationTypeDoorPhaseCard from '../../../components/admin/RegistrationTypeDoorPhaseCard.vue';
import RegistrationTypeOfferCard from '../../../components/admin/RegistrationTypeOfferCard.vue';
import RegistrationTypePriceCard from '../../../components/admin/RegistrationTypePriceCard.vue';
import RegistrationTypeQuotasCard from '../../../components/admin/RegistrationTypeQuotasCard.vue';
import RegistrationTypeSalesWindowCard from '../../../components/admin/RegistrationTypeSalesWindowCard.vue';
import RegistrationTypeEntryConditionsCard from '../../../components/RegistrationTypeEntryConditionsCard.vue';
import RegistrationTypeGrantsCard from '../../../components/RegistrationTypeGrantsCard.vue';
import RegistrationTypePaymentCard from '../../../components/RegistrationTypePaymentCard.vue';
import {
    settlementAxisOf,
    settlementForAxis,
} from '../../../lib/paymentMethods';

/**
 * One registration type: its axes (ADR-0005), the grants a confirmed
 * registration is entitled to, its price declaration (ADR-0017), and the
 * quotas it draws on.
 *
 * Once registrations exist, the terms freeze — `UpdateRegistrationType`
 * refuses to change them, because the Actions read the type's *current* axes
 * when a payment lands or an approval is given, so an edit would reinterpret
 * existing registrations rather than migrate them. The form disables exactly
 * those fields rather than letting someone type into a refusal.
 */
type Grant = Konventix.Registration.Data.GrantData;

const props = defineProps<{
    type: Konventix.Registration.Data.RegistrationTypeData & {
        id: string;
        brandName: string;
    };
    events: { id: string; name: string; brandId: string }[];
    quotas: { id: string; name: string; capacity: number; consumed: number }[];
    entryConditions: {
        id: string;
        key: string;
        name: string;
        assertionText: string;
        verification: string;
        archived: boolean;
    }[];
    entryConditionAssertions: Record<string, number>;
    alternativeTypes: { id: string; name: string }[];
    options: Record<string, string[]>;
    /** ADR-0091: what the payment-method picker offers. */
    paymentMethods: Konventix.Platform.Data.PaymentMethodOptionData[];
    eventPageUrl: string | null;
    registrations: number;
    termsFrozen: boolean;
    seatingSlots: Konventix.Platform.Data.SlotEntryData[];
}>();

/**
 * The sales window is an instant, and a `datetime-local` control is a wall
 * clock — so the conversion between them belongs in the browser, which is
 * the only party that knows the zone (#237, the rule #202 settled for the
 * policy editor and `@/lib/datetime` now owns for both).
 *
 * What it replaced: the page sent the typed digits through as
 * `Y-m-d H:i:s` and the backend read them in `config('app.timezone')`. An
 * operator in Europe/Berlin who typed 10:17 got a window that opened at
 * 12:17 on their own clock, and the landing page said so. The hint below
 * used to name the *application's* zone and echo the value converted out of
 * it, which confirmed the wrong number rather than catching it; it now names
 * the operator's own zone, because that is the clock the field speaks.
 *
 * A wall clock inside a DST gap — 02:30 on the spring-forward night — is
 * shifted to the hour that does exist, so the echo differs from what was
 * typed. There is no other honest answer for a sales window, and the hint
 * says so rather than letting the field look like it lost the value.
 *
 * The hint, the echo and the zone-naming are `DateTimeField`'s since #242 —
 * three pages had grown three versions of the same field.
 */
const form = useForm({
    eventId: props.type.eventId,
    name: props.type.name,
    visibility: props.type.visibility,
    approval: props.type.approval,
    // ADR-0091 point 2: "paid" goes out as `instant` and the server derives
    // `invoice` from a list of exactly `[invoice]`.
    settlement: settlementForAxis(settlementAxisOf(props.type.settlement)),
    confirmationGate: props.type.confirmationGate,
    termsDays: props.type.termsDays,
    maxQuantityPerRegistration: props.type.maxQuantityPerRegistration,
    isAddOn: props.type.isAddOn,
    grants: props.type.grants.map((grant) => ({ ...grant })) as Grant[],
    priceDeclaration: props.type.priceDeclaration
        ? { ...props.type.priceDeclaration }
        : null,
    quotaIds: [...props.type.quotaIds],
    // Not frozen (D-REG-19): a sold type still accepts a new condition, and
    // the card warns about what that leaves *not asserted* before saving.
    entryConditionIds: [...props.type.entryConditionIds],
    alternativeRegistrationTypeId: props.type.alternativeRegistrationTypeId,
    salesStart: toLocalDateTimeInput(props.type.salesStart),
    salesEnd: toLocalDateTimeInput(props.type.salesEnd),
    // Not frozen (ADR-0091 point 1): snapshotted on every settlement request.
    paymentMethods: [...props.type.paymentMethods],
    defaultPaymentMethod: props.type.defaultPaymentMethod,
    // #823, not frozen: the door sale reaches new bookings only.
    doorStartsAt: toLocalDateTimeInput(props.type.doorStartsAt),
    doorFeeNet: props.type.doorFeeNet,
    doorPaymentMethods: [...props.type.doorPaymentMethods],
});

useUnsavedChanges(() => form.isDirty);

const needsPrice = computed(() => settlementAxisOf(form.settlement) === 'paid');

watch(needsPrice, (priced) => {
    if (props.termsFrozen) {
        return;
    }

    form.priceDeclaration = priced
        ? (form.priceDeclaration ?? {
              unitAmountNet: '0.00',
              taxClass: 'standard',
              display: 'net',
          })
        : null;
});

function submit(): void {
    form.transform((data) => ({
        ...data,
        salesStart: toInstant(data.salesStart),
        salesEnd: toInstant(data.salesEnd),
        // A type that is not paid for has no door sale to send.
        doorStartsAt: needsPrice.value ? toInstant(data.doorStartsAt) : null,
        doorFeeNet: needsPrice.value ? data.doorFeeNet || null : null,
        doorPaymentMethods: needsPrice.value ? data.doorPaymentMethods : [],
        // An emptied number input is "no ceiling of its own", which is one
        // (Task 19) — not the empty string the browser hands over.
        maxQuantityPerRegistration:
            data.maxQuantityPerRegistration === null ||
            (data.maxQuantityPerRegistration as unknown as string) === ''
                ? null
                : Number(data.maxQuantityPerRegistration),
    })).put(updateType(props.type.id).url, {
        preserveScroll: true,
        onError: () => focusFirstInvalid(),
    });
}
</script>

<template>
    <Head :title="$t(':name — Registration type', { name: props.type.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.type.name"
            :description="props.type.brandName"
        >
            <span
                v-if="props.termsFrozen"
                class="inline-flex rounded-full bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning"
            >
                {{
                    $tChoice(
                        '{1} :count registration — terms frozen|[2,*] :count registrations — terms frozen',
                        props.registrations,
                    )
                }}
            </span>
            <Button variant="outline" as-child>
                <Link :href="typesIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All types') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form
            class="grid grid-cols-1 gap-6 lg:grid-cols-3"
            novalidate
            @submit.prevent="submit"
        >
            <div class="flex flex-col gap-6 lg:col-span-2">
                <RegistrationTypeOfferCard
                    v-model:name="form.name"
                    v-model:event-id="form.eventId"
                    v-model:visibility="form.visibility"
                    v-model:approval="form.approval"
                    v-model:confirmation-gate="form.confirmationGate"
                    v-model:max-quantity-per-registration="
                        form.maxQuantityPerRegistration
                    "
                    v-model:is-add-on="form.isAddOn"
                    :terms-frozen="props.termsFrozen"
                    :events="props.events"
                    :options="props.options"
                    :event-page-url="props.eventPageUrl"
                    :errors="form.errors"
                />

                <RegistrationTypeGrantsCard
                    v-model="form.grants"
                    :kinds="props.options.grantKind"
                    :disabled="props.termsFrozen"
                    :error="form.errors.grants"
                    :errors="form.errors"
                    :seating-slots="props.seatingSlots"
                />

                <RegistrationTypeEntryConditionsCard
                    v-model="form.entryConditionIds"
                    v-model:alternative-type-id="
                        form.alternativeRegistrationTypeId
                    "
                    :conditions="props.entryConditions"
                    :assertion-counts="props.entryConditionAssertions"
                    :saved-ids="props.type.entryConditionIds"
                    :registrations="props.registrations"
                    :alternative-types="props.alternativeTypes"
                    :error="form.errors.entryConditionIds"
                    :alternative-error="
                        form.errors.alternativeRegistrationTypeId
                    "
                />
            </div>

            <div class="flex flex-col gap-6">
                <RegistrationTypePaymentCard
                    v-model:settlement="form.settlement"
                    v-model:payment-methods="form.paymentMethods"
                    v-model:default-payment-method="form.defaultPaymentMethod"
                    v-model:terms-days="form.termsDays"
                    :axis-options="props.options.settlementAxis ?? []"
                    :catalogue="props.paymentMethods"
                    :terms-frozen="props.termsFrozen"
                    :errors="form.errors"
                />

                <RegistrationTypePriceCard
                    v-model:price-declaration="form.priceDeclaration"
                    :needs-price="needsPrice"
                    :settlement="form.settlement"
                    :terms-frozen="props.termsFrozen"
                    :options="props.options"
                    :errors="form.errors"
                />

                <RegistrationTypeSalesWindowCard
                    v-model:sales-start="form.salesStart"
                    v-model:sales-end="form.salesEnd"
                    :errors="form.errors"
                />

                <RegistrationTypeDoorPhaseCard
                    v-if="needsPrice"
                    v-model:door-starts-at="form.doorStartsAt"
                    v-model:door-fee-net="form.doorFeeNet"
                    v-model:door-payment-methods="form.doorPaymentMethods"
                    :catalogue="props.paymentMethods"
                    :payment-methods="form.paymentMethods"
                    :errors="form.errors"
                />

                <RegistrationTypeQuotasCard
                    v-model:quota-ids="form.quotaIds"
                    :quotas="props.quotas"
                    :errors="form.errors"
                />

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </div>
        </form>
    </div>
</template>

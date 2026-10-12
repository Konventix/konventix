<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDate } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { useRegistrationCouponCodes } from './useRegistrationCouponCodes';

/**
 * Commerce's contribution to Registration's `registration.coupons` slot
 * (coupons spec §6): the code field and "Available for you" on an
 * invoice-settled type's form. Props come from `RegistrationCouponOffer`;
 * the applied codes leave as hidden `couponCodes[]` inputs of the form this
 * renders inside, and the submission reserves them under lock. Mode `hint`
 * (an instant type, whose codes are entered in the cart) only names the
 * person's own fitting codes.
 */
type Offer = {
    code: string;
    name: string;
    summary: string;
    validUntil: string | null;
};

const props = withDefaults(
    defineProps<{
        mode: 'field' | 'hint' | 'none';
        showField?: boolean;
        available?: Offer[];
        previewUrl?: string;
        inviteToken?: string | null;
        currency?: string;
        maxCodes?: number;
        errors?: Record<string, string>;
    }>(),
    {
        showField: false,
        available: () => [],
        previewUrl: '',
        inviteToken: null,
        currency: 'EUR',
        maxCodes: 5,
        errors: () => ({}),
    },
);

const root = ref<HTMLElement | null>(null);
const typed = ref('');

const { codes, preview, error, processing, apply, remove, requantified } =
    useRegistrationCouponCodes({
        previewUrl: () => props.previewUrl,
        inviteToken: () => props.inviteToken,
        max: props.maxCodes,
        // The quantity input belongs to the registration form around this
        // component; read at check time so a changed number is priced.
        quantity: () => {
            const input = root.value
                ?.closest('form')
                ?.querySelector<HTMLInputElement>('input[name="quantity"]');
            const value = Number(input?.value ?? 1);

            return Number.isInteger(value) && value > 0 ? value : 1;
        },
    });

// The quantity input sits in the surrounding form: a changed number
// re-prices the applied codes (delegated, so a re-rendered input is caught).
function onFormInput(event: Event): void {
    if ((event.target as HTMLInputElement | null)?.name === 'quantity') {
        requantified();
    }
}

onMounted(() =>
    root.value?.closest('form')?.addEventListener('input', onFormInput),
);
onBeforeUnmount(() =>
    root.value?.closest('form')?.removeEventListener('input', onFormInput),
);

// Every refusal, not the first: the local one (lines split on \n) or the
// submission's per-code `couponCodes.N` errors (plus a bare `couponCodes`).
const messages = computed<string[]>(() => {
    if (error.value !== null) {
        return error.value.split('\n');
    }

    return Object.entries(props.errors)
        .filter(
            ([key]) => key === 'couponCodes' || key.startsWith('couponCodes.'),
        )
        .map(([, message]) => message);
});

async function applyTyped(): Promise<void> {
    if (await apply(typed.value)) {
        typed.value = '';
    }
}
</script>

<template>
    <div
        v-if="props.mode === 'hint' && props.available.length > 0"
        class="rounded-surfaces-inset edge-surfaces border-border bg-subtle p-3 text-sm text-text"
        data-test="registration-coupon-hint"
    >
        <p>
            {{
                $t(
                    'You hold coupons for this event. Apply them in your cart after you submit.',
                )
            }}
        </p>
        <ul class="mt-2 flex flex-col gap-1">
            <li
                v-for="offer in props.available"
                :key="offer.code"
                class="flex flex-wrap items-baseline gap-2"
            >
                <span class="font-mono font-medium break-all">{{
                    offer.code
                }}</span>
                <span class="text-text-muted"
                    >{{ offer.name }} · {{ offer.summary }}</span
                >
            </li>
        </ul>
    </div>

    <div
        v-else-if="props.mode === 'field'"
        ref="root"
        class="grid gap-3"
        data-test="registration-coupon-codes"
    >
        <input
            v-for="code in codes"
            :key="code"
            type="hidden"
            name="couponCodes[]"
            :value="code"
        />

        <div v-if="props.showField" class="grid gap-2">
            <Label for="registration-coupon-code">{{
                $t('Coupon code')
            }}</Label>
            <div class="flex gap-2">
                <Input
                    id="registration-coupon-code"
                    v-model="typed"
                    autocomplete="off"
                    class="max-w-48 uppercase"
                    @keydown.enter.prevent="applyTyped"
                />
                <Button
                    type="button"
                    variant="outline"
                    :disabled="processing || typed.trim() === ''"
                    @click="applyTyped"
                >
                    {{ $t('Apply') }}
                </Button>
            </div>
        </div>

        <div v-if="props.available.length > 0" class="grid gap-2">
            <p class="text-sm font-medium text-text">
                {{ $t('Available for you') }}
            </p>
            <ul class="grid gap-2">
                <li
                    v-for="offer in props.available"
                    :key="offer.code"
                    class="flex items-center justify-between gap-3 rounded-surfaces-inset edge-surfaces border-border px-3 py-2 text-sm"
                >
                    <span class="flex min-w-0 flex-col">
                        <span class="truncate text-text">{{ offer.name }}</span>
                        <span class="text-xs break-words text-text-muted">
                            {{ offer.summary }}
                            <template v-if="offer.validUntil">
                                ·
                                {{
                                    $t('valid until :date', {
                                        date: formatDate(offer.validUntil),
                                    })
                                }}
                            </template>
                        </span>
                    </span>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        class="shrink-0"
                        :disabled="processing || codes.includes(offer.code)"
                        @click="apply(offer.code)"
                    >
                        {{
                            codes.includes(offer.code)
                                ? $t('Applied')
                                : $t('Apply')
                        }}
                    </Button>
                </li>
            </ul>
        </div>

        <ul v-if="codes.length > 0" class="flex flex-wrap gap-2">
            <li
                v-for="code in codes"
                :key="code"
                class="flex items-center gap-2 rounded-controls-pill edge-controls border-border bg-surface-raised px-3 py-1 font-mono text-xs"
            >
                {{ code }}
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="h-5 px-1"
                    @click="remove(code)"
                >
                    <span aria-hidden="true">×</span>
                    <span class="sr-only">{{
                        $t('Remove :code', { code })
                    }}</span>
                </Button>
            </li>
        </ul>

        <p
            v-if="preview !== null && preview.ok"
            class="text-sm text-text-muted"
            role="status"
        >
            {{
                $t('Discount −:discount · new total :total', {
                    discount: formatMoney(
                        preview.discountGross,
                        props.currency,
                    ),
                    total: formatMoney(preview.totalGross, props.currency),
                })
            }}
        </p>

        <InputError
            v-for="message in messages"
            :key="message"
            :message="message"
            data-test="registration-coupon-error"
        />
    </div>
</template>

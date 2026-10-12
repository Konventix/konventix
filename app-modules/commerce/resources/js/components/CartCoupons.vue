<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Tag, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { formatDate } from '@/lib/datetime';
import {
    destroy as destroyCoupon,
    store as storeCoupon,
} from '@/routes/commerce/cart/coupons';

/**
 * Codes on the cart (ADR-0079, spec §6): the codes applied, the field to
 * type one, and "Available for you" — the person's personal codes, offered
 * with an Apply button and never applied by themselves (D-CPN-08).
 *
 * The field shows only when typing could help (`acceptsCodes`, D-CPN-14);
 * the block disappears entirely for a brand without codes. A code the
 * server dropped since the last render is named with its reason, once.
 *
 * Every action is its own immediate request (`router.post`/`delete`), like
 * the cart's quantity controls — no draft state, no dirty guard
 * (ADR-0038). A refusal is the server's error on `code`, linked to the field
 * through `useFormField` (ADR-0055, #180) and focused on return.
 */
type CartCoupon = Konventix.Commerce.Data.CartCouponData;
type AvailableCoupon = Konventix.Commerce.Data.AvailableCouponData;
type DroppedCoupon = Konventix.Commerce.Data.DroppedCouponData;

defineProps<{
    coupons: CartCoupon[];
    availableCoupons: AvailableCoupon[];
    droppedCoupons: DroppedCoupon[];
    acceptsCodes: boolean;
    currency: string;
}>();

const page = usePage();
const codeError = computed(() => page.props.errors.code);
const codeField = useFormField('code', { scope: 'cart' });
const code = ref('');
const busy = ref<string | null>(null);

function apply(value: string): void {
    if (value.trim() === '') {
        return;
    }

    busy.value = value;
    router.post(
        storeCoupon().url,
        { code: value },
        {
            preserveScroll: true,
            onSuccess: () => (code.value = ''),
            onError: () => focusFirstInvalid(),
            onFinish: () => (busy.value = null),
        },
    );
}

function remove(coupon: CartCoupon): void {
    busy.value = coupon.id;
    router.delete(destroyCoupon(coupon.id).url, {
        preserveScroll: true,
        onFinish: () => (busy.value = null),
    });
}
</script>

<template>
    <section
        v-if="
            acceptsCodes ||
            coupons.length > 0 ||
            availableCoupons.length > 0 ||
            droppedCoupons.length > 0
        "
        class="flex flex-col gap-3 border-t border-border pt-4"
        data-test="cart-coupons"
    >
        <p
            v-for="dropped in droppedCoupons"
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

        <ul v-if="coupons.length > 0" class="flex flex-col gap-2">
            <li
                v-for="coupon in coupons"
                :key="coupon.id"
                class="flex items-center justify-between gap-3 text-sm"
            >
                <span class="flex min-w-0 items-center gap-2">
                    <Tag class="size-4 shrink-0 text-text-muted" />
                    <span class="font-medium break-all text-text">{{
                        coupon.code
                    }}</span>
                    <span class="truncate text-text-muted">{{
                        coupon.name
                    }}</span>
                </span>
                <button
                    type="button"
                    class="inline-flex size-8 items-center justify-center rounded-controls text-text-muted transition hover:bg-danger/10 hover:text-danger disabled:pointer-events-none disabled:opacity-50"
                    :disabled="busy === coupon.id"
                    :aria-label="$t('Remove code :code', { code: coupon.code })"
                    @click="remove(coupon)"
                >
                    <X class="size-4" />
                </button>
            </li>
        </ul>

        <form
            v-if="acceptsCodes"
            class="flex flex-col gap-2"
            @submit.prevent="apply(code)"
        >
            <Label :for="codeField.id">{{ $t('Discount code') }}</Label>
            <div class="flex gap-2">
                <Input
                    v-bind="codeField.inputAttrs(codeError)"
                    v-model="code"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                />
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="busy !== null || code.trim() === ''"
                >
                    {{ $t('Apply') }}
                </Button>
            </div>
        </form>

        <InputError :id="codeField.errorId" :message="codeError" />

        <div v-if="availableCoupons.length > 0" class="flex flex-col gap-2">
            <h2 class="text-sm font-medium text-text">
                {{ $t('Available for you') }}
            </h2>
            <ul class="flex flex-col gap-2">
                <li
                    v-for="coupon in availableCoupons"
                    :key="coupon.code"
                    class="flex items-center justify-between gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-3 text-sm"
                >
                    <span class="flex min-w-0 flex-col">
                        <span class="font-medium break-words text-text">{{
                            coupon.name
                        }}</span>
                        <span class="break-words text-text-muted">
                            {{ coupon.summary }}
                            <template v-if="coupon.validUntil">
                                ·
                                {{
                                    $t('valid until :date', {
                                        date: formatDate(coupon.validUntil),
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
                        :disabled="busy !== null"
                        :aria-label="$t('Apply :code', { code: coupon.code })"
                        @click="apply(coupon.code)"
                    >
                        {{ $t('Apply') }}
                    </Button>
                </li>
            </ul>
        </div>
    </section>
</template>

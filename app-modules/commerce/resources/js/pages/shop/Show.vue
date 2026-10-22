<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { displayUnitAmount, taxNote } from '@/lib/purchaseTexts';
import { login } from '@/routes';
import { store as storeCartLine } from '@/routes/commerce/cart/lines';
import AgeRestrictionBadge from '../../components/AgeRestrictionBadge.vue';
import FulfillmentNote from '../../components/FulfillmentNote.vue';

/**
 * One shop product (ADR-0047, Task 8/11). The buy button posts straight to
 * `commerce.cart.lines.store` — a single immediate action, not a draft form
 * (ADR-0038's dirty guard does not apply, the same reasoning `pay/Show.vue`
 * already applies to its own account buttons). A guest sees a sign-in link
 * in its place: `/login` sends them back here once they are, the same
 * round trip every other auth-gated action on a brand host makes.
 *
 * F5a: the youth-protection mark, the pre-order deadline (a product past it
 * cannot be added — the server refuses too, `AddProductToCart`) and the
 * deposit a variant carries, which is charged on top as its own line in the
 * cart (D-COM-26).
 *
 * F5b: how the goods reach the buyer (`FulfillmentNote`) — for pickup at the
 * event its pickup point, and no buy button while the event has none
 * (`pickupPointMissing`; the server refuses too).
 */
type Variant = Konventix.Commerce.Data.ShopVariantData;
type Product = Konventix.Commerce.Data.ShopProductData;

const props = defineProps<{
    product: Product;
    /** The brand's currency (#234) — never a hardcoded symbol. */
    currency: string;
    /** F5b (D-COM-28): where `pickup` goods are collected; empty otherwise. */
    pickupAddress: string[];
}>();

const page = usePage();
const isGuest = computed(() => page.props.auth.user === null);
const quantityError = computed(() => page.props.errors.quantity);
// F5c: set with a refusal for want of a ticket in the buyer's own name.
const ticketsUrl = computed(() => page.props.errors.ticketsUrl ?? null);
// #180: a refused quantity is tied to the quantity field.
const quantityField = useFormField('quantity', { scope: 'shop' });
const adding = ref(false);

const firstAvailable = props.product.variants.find(
    (variant: Variant) => variant.remaining > 0,
);
const selectedVariantId = ref<string | null>(
    (firstAvailable ?? props.product.variants[0])?.id ?? null,
);

const selectedVariant = computed<Variant | null>(
    () =>
        props.product.variants.find(
            (variant) => variant.id === selectedVariantId.value,
        ) ?? null,
);

const quantity = ref(1);

// D-COM-33: past the deadline there is nothing to add; the flag is the
// server's (recomputed for every response, never cached).
const closed = computed(
    () => props.product.preOrderClosed || props.product.pickupPointMissing,
);

// D-COM-26: the deposit of the chosen variant, in the product's own net-or-
// gross terms (a variant carries its own, or inherits the product's).
const selectedDeposit = computed<string | null>(() => {
    const variant = selectedVariant.value;

    if (variant === null || variant.depositNet === null) {
        return null;
    }

    return props.product.priceDisplay === 'gross'
        ? (variant.depositGross ?? variant.depositNet)
        : variant.depositNet;
});

// PAngV (#3): what a variant costs is shown in the same net-or-gross terms
// the product is priced in, and both amounts come from the server.
function variantAmount(variant: Variant): string {
    return displayUnitAmount({
        unitAmountNet: variant.unitAmountNet,
        unitAmountGross: variant.unitAmountGross,
        priceDisplay: props.product.priceDisplay,
    });
}

function addToCart(): void {
    if (selectedVariantId.value === null) {
        return;
    }

    adding.value = true;
    router.post(
        storeCartLine().url,
        { variantId: selectedVariantId.value, quantity: quantity.value },
        {
            preserveScroll: true,
            onError: () => focusFirstInvalid(),
            onFinish: () => (adding.value = false),
        },
    );
}
</script>

<template>
    <Head :title="props.product.name" />

    <div
        class="mx-auto flex w-full max-w-2xl flex-col gap-8 p-6 text-text lg:p-8"
    >
        <img
            v-if="props.product.imageUrl"
            :src="props.product.imageUrl"
            :alt="props.product.name"
            class="aspect-video w-full rounded-surfaces object-cover"
        />

        <div class="flex flex-col gap-2">
            <div class="flex flex-wrap items-center gap-3">
                <Heading as="h1" :title="props.product.name" />
                <AgeRestrictionBadge
                    :restriction="props.product.ageRestriction"
                />
                <span
                    v-if="props.product.soldOut"
                    class="rounded-controls-pill edge-controls-flat bg-danger/15 px-2 py-0.5 text-xs font-medium text-danger shadow-controls-flat"
                >
                    {{ $t('Sold out') }}
                </span>
            </div>

            <p
                v-if="props.product.description"
                class="max-w-prose text-text-muted"
            >
                {{ props.product.description }}
            </p>

            <p class="text-lg font-medium text-text">
                {{
                    formatMoney(
                        displayUnitAmount(props.product),
                        props.currency,
                    )
                }}
                <span class="text-sm font-normal text-text-muted">
                    {{
                        taxNote(
                            props.product.priceDisplay,
                            props.product.smallBusinessScheme,
                        )
                    }}
                </span>
            </p>

            <p
                v-if="props.product.ageRestriction !== 'none'"
                class="text-sm text-text-muted"
                data-test="age-note"
            >
                {{
                    $t(
                        'Youth protection: only for people aged :age or older. The goods are handed over to people of that age only.',
                        {
                            age: props.product.ageRestriction,
                        },
                    )
                }}
            </p>

            <FulfillmentNote
                :type="props.product.fulfillmentType"
                :pickup-point-name="props.product.pickupPointName"
                :missing="props.product.pickupPointMissing"
                :pickup-address="props.pickupAddress"
            />

            <p
                v-if="props.product.preOrderDeadlineAt"
                class="text-sm"
                :class="
                    props.product.preOrderClosed
                        ? 'font-medium text-danger'
                        : 'text-text-muted'
                "
                data-test="pre-order-deadline"
            >
                <template v-if="props.product.preOrderClosed">
                    {{
                        $t('Pre-orders closed on :deadline.', {
                            deadline: formatDateTime(
                                props.product.preOrderDeadlineAt,
                            ),
                        })
                    }}
                </template>
                <template v-else>
                    {{
                        $t('Pre-order until :deadline.', {
                            deadline: formatDateTime(
                                props.product.preOrderDeadlineAt,
                            ),
                        })
                    }}
                </template>
            </p>
        </div>

        <div
            class="flex flex-col gap-4 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        >
            <div class="grid grid-cols-[minmax(0,1fr)] gap-2">
                <Label for="shop-variant">{{ $t('Variant') }}</Label>
                <NativeSelect
                    id="shop-variant"
                    v-model="selectedVariantId"
                    :disabled="props.product.soldOut || closed"
                >
                    <option
                        v-for="variant in props.product.variants"
                        :key="variant.id"
                        :value="variant.id"
                        :disabled="variant.remaining === 0"
                    >
                        {{ variant.label ?? props.product.name }}
                        <template v-if="variant.remaining === 0">
                            — {{ $t('sold out') }}
                        </template>
                        <template v-else>
                            —
                            {{
                                formatMoney(
                                    variantAmount(variant),
                                    props.currency,
                                )
                            }}
                            {{
                                taxNote(
                                    props.product.priceDisplay,
                                    props.product.smallBusinessScheme,
                                )
                            }}
                        </template>
                    </option>
                </NativeSelect>
            </div>

            <div class="grid gap-2">
                <Label :for="quantityField.id">{{ $t('Quantity') }}</Label>
                <Input
                    v-model.number="quantity"
                    v-bind="quantityField.inputAttrs(quantityError)"
                    type="number"
                    min="1"
                    :max="selectedVariant?.remaining ?? 1"
                    :disabled="props.product.soldOut || closed"
                    class="w-24"
                />
            </div>

            <p
                v-if="selectedDeposit !== null"
                class="text-sm text-text-muted"
                data-test="deposit-note"
            >
                {{
                    $t(
                        'plus :amount deposit per unit, added as its own line in your cart.',
                        {
                            amount: formatMoney(
                                selectedDeposit,
                                props.currency,
                            ),
                        },
                    )
                }}
            </p>

            <p class="text-sm text-text-muted" data-test="hold-hint">
                {{
                    $t('Reserved for :minutes minutes once in your cart.', {
                        minutes: String(page.props.cart.holdMinutes),
                    })
                }}
            </p>

            <Button v-if="isGuest" as-child class="w-fit">
                <Link :href="login()">{{ $t('Sign in to buy') }}</Link>
            </Button>
            <template v-else>
                <Button
                    type="button"
                    :disabled="props.product.soldOut || closed || adding"
                    class="w-fit"
                    @click="addToCart"
                >
                    {{ $t('Add to cart') }}
                </Button>
                <InputError
                    :id="quantityField.errorId"
                    :message="quantityError"
                />
                <!--
                    F5c: a missing ticket names its way out — the buyer
                    assigns a ticket they bought to themselves.
                -->
                <Link
                    v-if="ticketsUrl"
                    :href="ticketsUrl"
                    class="text-sm underline underline-offset-4"
                    data-test="tickets-link"
                >
                    {{ $t('Open My tickets') }}
                </Link>
            </template>
        </div>
    </div>
</template>

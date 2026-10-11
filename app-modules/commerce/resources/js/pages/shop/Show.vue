<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { formatMoney } from '@/lib/money';
import { displayUnitAmount, taxNote } from '@/lib/purchaseTexts';
import { login } from '@/routes';
import { store as storeCartLine } from '@/routes/commerce/cart/lines';

/**
 * One shop product (ADR-0047, Task 8/11). The buy button posts straight to
 * `commerce.cart.lines.store` — a single immediate action, not a draft form
 * (ADR-0038's dirty guard does not apply, the same reasoning `pay/Show.vue`
 * already applies to its own account buttons). A guest sees a sign-in link
 * in its place: `/login` sends them back here once they are, the same
 * round trip every other auth-gated action on a brand host makes.
 */
type Variant = Konventix.Commerce.Data.ShopVariantData;
type Product = Konventix.Commerce.Data.ShopProductData;

const props = defineProps<{
    product: Product;
    /** The brand's currency (#234) — never a hardcoded symbol. */
    currency: string;
}>();

const page = usePage();
const isGuest = computed(() => page.props.auth.user === null);
const quantityError = computed(() => page.props.errors.quantity);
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
        </div>

        <div
            class="flex flex-col gap-4 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        >
            <div class="grid gap-2">
                <Label for="shop-variant">{{ $t('Variant') }}</Label>
                <select
                    id="shop-variant"
                    v-model="selectedVariantId"
                    :disabled="props.product.soldOut"
                    class="h-9 rounded-controls edge-controls border-border bg-surface px-3 text-sm shadow-controls-flat disabled:cursor-not-allowed disabled:opacity-60"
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
                </select>
            </div>

            <div class="grid gap-2">
                <Label :for="quantityField.id">{{ $t('Quantity') }}</Label>
                <Input
                    v-model.number="quantity"
                    v-bind="quantityField.inputAttrs(quantityError)"
                    type="number"
                    min="1"
                    :max="selectedVariant?.remaining ?? 1"
                    :disabled="props.product.soldOut"
                    class="w-24"
                />
            </div>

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
                    :disabled="props.product.soldOut || adding"
                    class="w-fit"
                    @click="addToCart"
                >
                    {{ $t('Add to cart') }}
                </Button>
                <InputError
                    :id="quantityField.errorId"
                    :message="quantityError"
                />
            </template>
        </div>
    </div>
</template>

<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import {
    destroy as destroyProduct,
    index as productsIndex,
    update as updateProduct,
} from '@/routes/admin/products';
import ProductDetailsCard from '../../../components/admin/ProductDetailsCard.vue';
import type { ProductFormFields } from '../../../components/admin/productFormFields';
import ProductVariantsCard from '../../../components/admin/ProductVariantsCard.vue';

type Product = Konventix.Commerce.Data.ProductData;

const props = defineProps<{
    product: Product;
    taxClasses: Konventix.Commerce.Enums.TaxClass[];
    priceDisplays: Konventix.Commerce.Enums.PriceDisplay[];
    ageRestrictions: Konventix.Commerce.Enums.AgeRestriction[];
    /** F5a: the product's brand's categories, in shop order. */
    categories: Konventix.Commerce.Data.ProductCategoryOptionData[];
    media: Konventix.Platform.Data.MediaItemData[];
    events: { id: string; name: string; brandId: string }[];
    /** F5b (D-COM-21, D-COM-28): every type, `shipping` not selectable yet. */
    fulfillmentTypes: Konventix.Commerce.Data.FulfillmentTypeOptionData[];
    /** F5b (D-COM-25): each event of the brand and its pickup point. */
    pickupPoints: Konventix.Commerce.Data.PickupPointStatusData[];
    /** F5b (D-COM-28): where `pickup` is collected, one line per part. */
    pickupAddress: string[];
}>();

const form = useForm<ProductFormFields>({
    name: props.product.name,
    slug: props.product.slug,
    description: props.product.description,
    eventId: props.product.eventId,
    imageMediaId: props.product.imageMediaId,
    taxClass: props.product.taxClass,
    unitAmountNet: props.product.unitAmountNet,
    priceDisplay: props.product.priceDisplay,
    published: props.product.published,
    categoryId: props.product.categoryId,
    ageRestriction: props.product.ageRestriction,
    preOrderDeadlineAt: toLocalDateTimeInput(props.product.preOrderDeadlineAt),
    depositGross: props.product.depositGross,
    fulfillmentType: props.product.fulfillmentType,
    stockCapacity: props.product.variants[0]?.stockCapacity ?? 0,
    variants: props.product.variants.map((variant) => ({ ...variant })),
});

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    // `position` is the array's own order, not whatever the client happened
    // to carry on each row — finalized here so a drag or keyboard reorder
    // always lands correctly regardless of how the rows got here.
    form.transform((data) => ({
        ...data,
        preOrderDeadlineAt: toInstant(data.preOrderDeadlineAt),
        // An emptied input posts '' — read as "no deposit of its own".
        depositGross: data.depositGross || null,
        variants: data.variants.map((variant, index) => ({
            id: variant.id,
            label: variant.label,
            sku: variant.sku,
            unitAmountNet: variant.unitAmountNet,
            depositGross: variant.depositGross || null,
            stockCapacity: variant.stockCapacity,
            position: index,
        })),
    })).put(updateProduct(props.product.id).url, { preserveScroll: true });
}

const ask = useConfirm();

async function remove(): Promise<void> {
    if (
        !(await ask({
            title: trans('Delete “:name”? This cannot be undone.', {
                name: props.product.name,
            }),
            confirmLabel: trans('Delete'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroyProduct(props.product.id).url);
}
</script>

<template>
    <Head :title="props.product.name" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.product.name"
            :description="
                $t('Product of :brand', { brand: props.product.brandName })
            "
        >
            <Button variant="ghost" @click="remove">
                <Trash2 class="size-4 text-danger" />
                {{ $t('Delete') }}
            </Button>
        </AdminPageHeader>

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <ProductDetailsCard
                :product-form="form"
                :brand-id="props.product.brandId"
                :tax-classes="props.taxClasses"
                :price-displays="props.priceDisplays"
                :age-restrictions="props.ageRestrictions"
                :categories="props.categories"
                :media="props.media"
                :events="props.events"
                :fulfillment-types="props.fulfillmentTypes"
                :pickup-points="props.pickupPoints"
                :pickup-address="props.pickupAddress"
            />

            <ProductVariantsCard :product-form="form" />

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save product') }}
                </Button>
                <span
                    v-if="form.isDirty"
                    role="status"
                    class="text-sm text-warning"
                    >{{ $t('Unsaved changes') }}</span
                >
                <Link
                    :href="productsIndex().url"
                    class="text-sm text-text-muted hover:text-text"
                    >{{ $t('Back to products') }}</Link
                >
            </div>
        </form>
    </div>
</template>

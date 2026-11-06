<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import {
    ageRestrictionLabel,
    priceDisplayLabel,
    taxClassLabel,
} from '../../lib/labels';
import type { ProductFormFields } from './productFormFields';
import ProductFulfillmentField from './ProductFulfillmentField.vue';

/**
 * The "Product" card of the product edit form: every field except the
 * variants. It edits the page's `useForm` object in place, so errors,
 * dirty tracking and `processing` stay the page's own.
 */
const props = defineProps<{
    productForm: InertiaForm<ProductFormFields>;
    brandId: string;
    taxClasses: Konventix.Commerce.Enums.TaxClass[];
    priceDisplays: Konventix.Commerce.Enums.PriceDisplay[];
    ageRestrictions: Konventix.Commerce.Enums.AgeRestriction[];
    categories: Konventix.Commerce.Data.ProductCategoryOptionData[];
    media: Konventix.Platform.Data.MediaItemData[];
    events: { id: string; name: string; brandId: string }[];
    fulfillmentTypes: Konventix.Commerce.Data.FulfillmentTypeOptionData[];
    pickupPoints: Konventix.Commerce.Data.PickupPointStatusData[];
    pickupAddress: string[];
}>();
const { canManageMedia } = useAdminCapabilities();
// The form is the page's to mutate; this card only binds its fields.
const form = props.productForm;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Product') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="product-name">{{ $t('Name') }}</Label>
                <Input id="product-name" v-model="form.name" />
                <InputError :message="form.errors.name" />
            </div>
            <div class="grid gap-2">
                <Label for="product-slug">{{ $t('Slug') }}</Label>
                <Input id="product-slug" v-model="form.slug" />
                <InputError :message="form.errors.slug" />
            </div>
            <div class="grid gap-2 sm:col-span-2">
                <Label for="product-description">{{ $t('Description') }}</Label>
                <textarea
                    id="product-description"
                    v-model="form.description"
                    rows="3"
                    class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                />
                <InputError :message="form.errors.description" />
            </div>
            <div class="grid gap-2">
                <Label for="product-event">{{ $t('Event') }}</Label>
                <NativeSelect id="product-event" v-model="form.eventId">
                    <option :value="null">{{ $t('No event') }}</option>
                    <option
                        v-for="event in props.events"
                        :key="event.id"
                        :value="event.id"
                    >
                        {{ event.name }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Optional — ties this product to one edition. Pickup at the event needs it.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.eventId" />
            </div>
            <div class="sm:col-span-2">
                <ProductFulfillmentField
                    v-model="form.fulfillmentType"
                    :event-id="form.eventId"
                    :fulfillment-types="props.fulfillmentTypes"
                    :pickup-points="props.pickupPoints"
                    :pickup-address="props.pickupAddress"
                    :error="form.errors.fulfillmentType"
                />
            </div>
            <div class="grid gap-2">
                <MediaPicker
                    v-model="form.imageMediaId"
                    :label="$t('Image')"
                    :media="props.media"
                    :brand-id="props.brandId"
                    :can-upload="canManageMedia"
                />
                <InputError :message="form.errors.imageMediaId" />
            </div>
            <div class="grid gap-2">
                <Label for="product-tax-class">{{ $t('Tax class') }}</Label>
                <NativeSelect id="product-tax-class" v-model="form.taxClass">
                    <option
                        v-for="taxClass in props.taxClasses"
                        :key="taxClass"
                        :value="taxClass"
                    >
                        {{ taxClassLabel(taxClass) }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.taxClass" />
            </div>
            <div class="grid gap-2">
                <Label for="product-price-display">
                    {{ $t('Price display') }}
                </Label>
                <NativeSelect
                    id="product-price-display"
                    v-model="form.priceDisplay"
                >
                    <option
                        v-for="priceDisplay in props.priceDisplays"
                        :key="priceDisplay"
                        :value="priceDisplay"
                    >
                        {{ priceDisplayLabel(priceDisplay) }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.priceDisplay" />
            </div>
            <div class="grid gap-2">
                <Label for="product-price">{{ $t('Price (net)') }}</Label>
                <Input
                    id="product-price"
                    v-model="form.unitAmountNet"
                    inputmode="decimal"
                />
                <p class="text-xs text-text-muted">
                    {{ $t('The default price; a variant may override it.') }}
                </p>
                <InputError :message="form.errors.unitAmountNet" />
            </div>
            <div class="grid gap-2">
                <Label for="product-deposit">{{ $t('Deposit (gross)') }}</Label>
                <Input
                    id="product-deposit"
                    v-model="form.depositGross"
                    inputmode="decimal"
                    :placeholder="$t('No deposit')"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Per unit, including VAT at the tax class above — the amount the buyer pays, e.g. 0.25 for a single-use bottle. It is charged as its own line, “Deposit”, on the cart, the order and the invoice, at exactly quantity × this amount; the net and the VAT are taken out of that. A variant may override it. Taking empties back is not part of the shop.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.depositGross" />
            </div>
            <div class="grid gap-2">
                <Label for="product-category">{{ $t('Category') }}</Label>
                <NativeSelect id="product-category" v-model="form.categoryId">
                    <option :value="null">
                        {{ $t('No category') }}
                    </option>
                    <option
                        v-for="category in props.categories"
                        :key="category.id"
                        :value="category.id"
                    >
                        {{ category.name }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'The shop groups products by category; products without one are listed last.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.categoryId" />
            </div>
            <div class="grid gap-2">
                <Label for="product-age-restriction">{{
                    $t('Age restriction')
                }}</Label>
                <NativeSelect
                    id="product-age-restriction"
                    v-model="form.ageRestriction"
                >
                    <option
                        v-for="restriction in props.ageRestrictions"
                        :key="restriction"
                        :value="restriction"
                    >
                        {{ ageRestrictionLabel(restriction) }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Shown in the shop, on the product page and in the cart. The age check at the handover comes with the pickup.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.ageRestriction" />
            </div>
            <div class="sm:col-span-2">
                <DateTimeField
                    id="product-pre-order-deadline"
                    v-model="form.preOrderDeadlineAt"
                    :label="$t('Pre-order deadline')"
                    :hint="
                        $t(
                            'Ordering stops at this moment, in the cart and at checkout. Overrides the category’s default; leave it empty to use the category’s deadline, or none.',
                        )
                    "
                    :error="form.errors.preOrderDeadlineAt"
                />
            </div>
            <div v-if="form.variants.length === 0" class="grid gap-2">
                <Label for="product-stock">{{ $t('Stock capacity') }}</Label>
                <Input
                    id="product-stock"
                    v-model.number="form.stockCapacity"
                    type="number"
                    min="0"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'No variants below — this capacity applies directly.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.stockCapacity" />
            </div>
            <div class="flex items-center gap-2">
                <Checkbox
                    id="product-published"
                    :model-value="form.published"
                    @update:model-value="
                        (value: boolean | 'indeterminate') =>
                            (form.published = value === true)
                    "
                />
                <Label for="product-published" class="font-normal">
                    {{ $t('Published') }}
                </Label>
            </div>
        </CardContent>
    </Card>
</template>

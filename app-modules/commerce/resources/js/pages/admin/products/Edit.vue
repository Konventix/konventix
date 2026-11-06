<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { GripVertical, Plus, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { useId } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useConfirm } from '@/composables/useConfirm';
import { useDragReorder } from '@/composables/useDragReorder';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import {
    destroy as destroyProduct,
    index as productsIndex,
    update as updateProduct,
} from '@/routes/admin/products';
import ProductFulfillmentField from '../../../components/admin/ProductFulfillmentField.vue';
import {
    ageRestrictionLabel,
    priceDisplayLabel,
    taxClassLabel,
} from '../../../lib/labels';

type Product = Konventix.Commerce.Data.ProductData;
type Variant = Konventix.Commerce.Data.ProductVariantData;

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
    fulfillmentTypes: {
        value: Konventix.Commerce.Enums.FulfillmentType;
        selectable: boolean;
    }[];
    /** F5b (D-COM-25): each event of the brand and its pickup point. */
    pickupPoints: Konventix.Commerce.Data.PickupPointStatusData[];
    /** F5b (D-COM-28): where `pickup` is collected, one line per part. */
    pickupAddress: string[];
}>();
const { canManageMedia } = useAdminCapabilities();

const form = useForm<{
    name: string;
    slug: string;
    description: string | null;
    eventId: string | null;
    imageMediaId: string | null;
    taxClass: Konventix.Commerce.Enums.TaxClass;
    unitAmountNet: string;
    priceDisplay: Konventix.Commerce.Enums.PriceDisplay;
    published: boolean;
    // F5a (D-COM-26, D-COM-33). The deadline is typed as the reader's wall
    // clock and sent as an instant (`toInstant`), like a sales window.
    categoryId: string | null;
    ageRestriction: Konventix.Commerce.Enums.AgeRestriction;
    preOrderDeadlineAt: string;
    // D-COM-34: entered gross, VAT included — the amount the buyer pays.
    depositGross: string | null;
    // F5b: how the goods reach the buyer; one type per order (D-COM-21).
    fulfillmentType: Konventix.Commerce.Enums.FulfillmentType;
    // Only read by the server when `variants` is empty — the capacity of
    // the single implicit variant a product with none still needs.
    stockCapacity: number;
    variants: Variant[];
}>({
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

const reorderHintId = useId();

const {
    draggingIndex,
    onDragStart,
    onDragEnter,
    onDrop,
    onDragEnd,
    onHandleKeydown,
} = useDragReorder<Variant>({
    get: () => form.variants,
    set: (next) => (form.variants = next),
});

function addVariant(): void {
    form.variants = [
        ...form.variants,
        {
            id: null,
            label: null,
            sku: null,
            unitAmountNet: null,
            stockCapacity: 0,
            position: form.variants.length,
            remaining: null,
            depositGross: null,
        },
    ];
}

function removeVariant(index: number): void {
    form.variants = form.variants.filter((_, i) => i !== index);
}

function errorFor(index: number, field: string): string | undefined {
    return (form.errors as Record<string, string>)[
        `variants.${index}.${field}`
    ];
}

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
                        <Label for="product-description">{{
                            $t('Description')
                        }}</Label>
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
                            :brand-id="props.product.brandId"
                            :can-upload="canManageMedia"
                        />
                        <InputError :message="form.errors.imageMediaId" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="product-tax-class">{{
                            $t('Tax class')
                        }}</Label>
                        <NativeSelect
                            id="product-tax-class"
                            v-model="form.taxClass"
                        >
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
                        <Label for="product-price">{{
                            $t('Price (net)')
                        }}</Label>
                        <Input
                            id="product-price"
                            v-model="form.unitAmountNet"
                            inputmode="decimal"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'The default price; a variant may override it.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.unitAmountNet" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="product-deposit">{{
                            $t('Deposit (gross)')
                        }}</Label>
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
                        <Label for="product-category">{{
                            $t('Category')
                        }}</Label>
                        <NativeSelect
                            id="product-category"
                            v-model="form.categoryId"
                        >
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
                        <Label for="product-stock">{{
                            $t('Stock capacity')
                        }}</Label>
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

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Variants') }}</CardTitle>
                </CardHeader>
                <CardContent class="flex flex-col gap-4">
                    <p class="text-sm text-text-muted">
                        {{
                            $t(
                                'One variant per size or pack, each with its own price, deposit and stock: label them with the size, e.g. “0,33 l”, “0,5 l” or “Crate of 20 × 0,5 l”.',
                            )
                        }}
                    </p>

                    <p :id="reorderHintId" class="sr-only">
                        {{
                            $t(
                                'Drag a variant to reorder it, or focus its reorder handle and press the up or down arrow key.',
                            )
                        }}
                    </p>

                    <p
                        v-if="form.variants.length === 0"
                        class="rounded-lg border border-dashed border-border px-4 py-8 text-center text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'No separate variants — the stock capacity above applies directly to the product.',
                            )
                        }}
                    </p>

                    <div
                        v-for="(variant, index) in form.variants"
                        :key="index"
                        draggable="true"
                        class="rounded-lg border border-border p-4"
                        :class="draggingIndex === index && 'opacity-60'"
                        @dragstart="onDragStart(index, $event)"
                        @dragenter.prevent="onDragEnter(index)"
                        @dragover.prevent
                        @drop.prevent="onDrop"
                        @dragend="onDragEnd"
                    >
                        <div class="mb-3 flex items-center gap-2">
                            <button
                                type="button"
                                class="cursor-grab rounded p-1 text-text-muted hover:text-text active:cursor-grabbing"
                                :aria-describedby="reorderHintId"
                                @keydown="onHandleKeydown(index, $event)"
                            >
                                <GripVertical class="size-4" />
                                <span class="sr-only">
                                    {{
                                        $t(
                                            'Reorder variant :variant, position :position of :total',
                                            {
                                                variant:
                                                    variant.label ??
                                                    String(index + 1),
                                                position: String(index + 1),
                                                total: String(
                                                    form.variants.length,
                                                ),
                                            },
                                        )
                                    }}
                                </span>
                            </button>
                            <span class="flex-1 text-sm font-medium">
                                {{
                                    variant.label ??
                                    $t('Variant :number', {
                                        number: String(index + 1),
                                    })
                                }}
                            </span>
                            <span
                                v-if="variant.id"
                                class="text-xs text-text-muted"
                            >
                                {{
                                    $t(':count remaining', {
                                        count: String(variant.remaining),
                                    })
                                }}
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="
                                    $t('Remove variant :number', {
                                        number: String(index + 1),
                                    })
                                "
                                @click="removeVariant(index)"
                            >
                                <Trash2 class="size-4" />
                            </Button>
                        </div>
                        <div
                            class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5"
                        >
                            <div class="grid gap-2">
                                <Label :for="`variant-${index}-label`">
                                    {{ $t('Label') }}
                                </Label>
                                <Input
                                    :id="`variant-${index}-label`"
                                    v-model="variant.label"
                                    :placeholder="$t('e.g. 0,33 l')"
                                />
                                <InputError
                                    :message="errorFor(index, 'label')"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`variant-${index}-sku`">
                                    {{ $t('SKU') }}
                                </Label>
                                <Input
                                    :id="`variant-${index}-sku`"
                                    v-model="variant.sku"
                                />
                                <InputError :message="errorFor(index, 'sku')" />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`variant-${index}-price`">
                                    {{ $t('Price override') }}
                                </Label>
                                <Input
                                    :id="`variant-${index}-price`"
                                    v-model="variant.unitAmountNet"
                                    inputmode="decimal"
                                    :placeholder="$t('Use product price')"
                                />
                                <InputError
                                    :message="errorFor(index, 'unitAmountNet')"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`variant-${index}-deposit`">
                                    {{ $t('Deposit override (gross)') }}
                                </Label>
                                <Input
                                    :id="`variant-${index}-deposit`"
                                    v-model="variant.depositGross"
                                    inputmode="decimal"
                                    :placeholder="$t('Use product deposit')"
                                />
                                <InputError
                                    :message="errorFor(index, 'depositGross')"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`variant-${index}-capacity`">
                                    {{ $t('Stock capacity') }}
                                </Label>
                                <Input
                                    :id="`variant-${index}-capacity`"
                                    v-model.number="variant.stockCapacity"
                                    type="number"
                                    min="0"
                                />
                                <InputError
                                    :message="errorFor(index, 'stockCapacity')"
                                />
                            </div>
                        </div>
                    </div>

                    <InputError :message="form.errors.variants" />

                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        class="self-start"
                        @click="addVariant"
                    >
                        <Plus class="size-4" />
                        {{ $t('Add variant') }}
                    </Button>
                </CardContent>
            </Card>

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

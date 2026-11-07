<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { store as createProduct } from '@/routes/admin/products';

/** The "New product" dialog of the products console (needs a brand picked in the shell). */
const props = defineProps<{ canCreate: boolean }>();

const open = ref(false);

/**
 * `SaveProductData` carries no `brandId` — creation resolves the brand from
 * the console's own selection, so the dialog collects just enough to get a
 * product on the shelf; everything else (image, event, tax class, variants)
 * is filled in on the editor this redirects to.
 */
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
    stockCapacity: number;
    variants: Konventix.Commerce.Data.ProductVariantData[];
}>({
    name: '',
    slug: '',
    description: null,
    eventId: null,
    imageMediaId: null,
    taxClass: 'standard',
    unitAmountNet: '0.00',
    priceDisplay: 'gross',
    published: false,
    stockCapacity: 0,
    variants: [],
});

useUnsavedChanges(() => open.value && form.isDirty);

function submit(): void {
    form.post(createProduct().url, {
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
}

// `brand` is not one of this form's own fields — `SaveProductData` carries
// no `brandId`, so the server reports "pick a brand first" under a key the
// form's own type doesn't know about.
const brandError = computed(
    () => (form.errors as Record<string, string>).brand,
);
</script>

<template>
    <Dialog
        :open="open"
        @update:open="
            (value: boolean) => {
                open = value;
                if (!value) {
                    form.reset();
                }
            }
        "
    >
        <DialogTrigger as-child>
            <Button :disabled="!props.canCreate">
                <Plus class="size-4" />
                {{ $t('New product') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Create product') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Image, event, tax class and variants are set on the next screen.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <InputError :message="brandError" />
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
                <div class="grid gap-2">
                    <Label for="product-price">{{ $t('Price (net)') }}</Label>
                    <Input
                        id="product-price"
                        v-model="form.unitAmountNet"
                        inputmode="decimal"
                    />
                    <InputError :message="form.errors.unitAmountNet" />
                </div>
                <div class="grid gap-2">
                    <Label for="product-stock">{{
                        $t('Stock capacity')
                    }}</Label>
                    <Input
                        id="product-stock"
                        v-model.number="form.stockCapacity"
                        type="number"
                        min="0"
                    />
                    <InputError :message="form.errors.stockCapacity" />
                </div>
                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Create') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>

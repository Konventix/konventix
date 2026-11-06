<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { GripVertical, Plus, Trash2 } from '@lucide/vue';
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useDragReorder } from '@/composables/useDragReorder';
import type { ProductFormFields } from './productFormFields';

type Variant = Konventix.Commerce.Data.ProductVariantData;

/**
 * The "Variants" card of the product edit form: add, remove, drag or
 * keyboard reorder, and edit the rows of the page's `useForm` object.
 */
const props = defineProps<{ productForm: InertiaForm<ProductFormFields> }>();
// The form is the page's to mutate; this card only edits its variants.
const form = props.productForm;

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
</script>

<template>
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
                                            variant.label ?? String(index + 1),
                                        position: String(index + 1),
                                        total: String(form.variants.length),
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
                    <span v-if="variant.id" class="text-xs text-text-muted">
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
                        <InputError :message="errorFor(index, 'label')" />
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
</template>

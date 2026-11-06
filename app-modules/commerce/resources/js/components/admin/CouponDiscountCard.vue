<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { couponKindLabel } from '../../lib/labels';
import type { CouponFormFields } from './couponEditor';

/** The "Discount" card of the coupon editor: name, kind, value, minimum, stacking. */
const props = defineProps<{
    couponForm: InertiaForm<CouponFormFields>;
    kinds: string[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.couponForm;

const valueLabel = computed(() =>
    form.kind === 'percent'
        ? trans('Percent')
        : form.kind === 'target_price'
          ? trans('Price each')
          : trans('Amount'),
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Discount') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2 sm:col-span-2">
                <Label for="coupon-name">{{
                    $t('Name (shown to buyers)')
                }}</Label>
                <Input id="coupon-name" v-model="form.name" />
                <p class="text-xs text-text-muted">
                    {{ $t('Shown to buyers next to their own codes.') }}
                </p>
                <InputError :message="form.errors.name" />
            </div>
            <div class="grid gap-2">
                <Label for="coupon-kind">{{ $t('Kind') }}</Label>
                <NativeSelect id="coupon-kind" v-model="form.kind">
                    <option
                        v-for="kind in props.kinds"
                        :key="kind"
                        :value="kind"
                    >
                        {{ couponKindLabel(kind) }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.kind" />
            </div>
            <div class="grid gap-2">
                <Label for="coupon-value">{{ valueLabel }}</Label>
                <Input
                    id="coupon-value"
                    v-model="form.value"
                    inputmode="decimal"
                />
                <p
                    v-if="form.kind !== 'percent'"
                    class="text-xs text-text-muted"
                >
                    {{
                        $t(
                            'Taken from the price as shown: gross where prices show gross, net where they show net.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.value" />
            </div>
            <div class="grid gap-2">
                <Label for="coupon-min-order">{{
                    $t('Minimum order (gross)')
                }}</Label>
                <Input
                    id="coupon-min-order"
                    v-model="form.minOrderGross"
                    inputmode="decimal"
                />
                <InputError :message="form.errors.minOrderGross" />
            </div>
            <div class="flex items-center gap-3 self-end">
                <Checkbox
                    id="coupon-combinable"
                    :model-value="form.combinable"
                    @update:model-value="
                        (value: boolean | 'indeterminate') =>
                            (form.combinable = value === true)
                    "
                />
                <Label for="coupon-combinable">{{
                    $t('Combines with other codes')
                }}</Label>
            </div>
        </CardContent>
    </Card>
</template>

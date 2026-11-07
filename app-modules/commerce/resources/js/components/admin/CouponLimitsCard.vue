<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { CouponFormFields } from './couponEditor';

/** The "Validity and limits" card of the coupon editor. */
const props = defineProps<{
    couponForm: InertiaForm<CouponFormFields>;
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.couponForm;

const takesUnitCap = computed(() => form.kind !== 'amount_per_order');
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Validity and limits') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <DateTimeField
                id="coupon-starts-at"
                v-model="form.startsAt"
                :label="$t('Valid from')"
                :error="form.errors.startsAt"
                required
            />
            <DateTimeField
                id="coupon-ends-at"
                v-model="form.endsAt"
                :label="$t('Valid until')"
                :hint="$t('Leave empty for no end.')"
                :error="form.errors.endsAt"
            />
            <div class="grid gap-2">
                <Label for="coupon-max-uses">{{ $t('Uses in total') }}</Label>
                <Input
                    id="coupon-max-uses"
                    v-model.number="form.maxUses"
                    type="number"
                    min="1"
                    :placeholder="$t('Unlimited')"
                />
                <InputError :message="form.errors.maxUses" />
            </div>
            <div class="grid gap-2">
                <Label for="coupon-max-per-person">{{
                    $t('Uses per person')
                }}</Label>
                <Input
                    id="coupon-max-per-person"
                    v-model.number="form.maxUsesPerPerson"
                    type="number"
                    min="1"
                    :placeholder="$t('Unlimited')"
                />
                <InputError :message="form.errors.maxUsesPerPerson" />
            </div>
            <div v-if="takesUnitCap" class="grid gap-2">
                <Label for="coupon-max-units">{{
                    $t('Units per order')
                }}</Label>
                <Input
                    id="coupon-max-units"
                    v-model.number="form.maxUnitsPerOrder"
                    type="number"
                    min="1"
                    :placeholder="$t('Unlimited')"
                />
                <p class="text-xs text-text-muted">
                    {{ $t('The most expensive units are discounted first.') }}
                </p>
                <InputError :message="form.errors.maxUnitsPerOrder" />
            </div>
        </CardContent>
    </Card>
</template>

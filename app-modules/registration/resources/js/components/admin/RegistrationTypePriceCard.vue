<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    priceDisplayLabel,
    settlementLabel,
    taxClassLabel,
} from '../../lib/labels';
import type { PriceDeclarationForm } from '../../lib/registrationTypeForm';
/**
 * The price declaration (ADR-0017). The page decides whether the type needs
 * one (`needsPrice`) and creates or drops the declaration; this edits its
 * three fields in place.
 */
const priceDeclaration = defineModel<PriceDeclarationForm | null>(
    'priceDeclaration',
    { required: true },
);

defineProps<{
    needsPrice: boolean;
    /** The wire value, only to name the settlement in the "no price" note. */
    settlement: string;
    termsFrozen: boolean;
    options: Record<string, string[]>;
    errors: Partial<Record<string, string>>;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Price') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p v-if="!needsPrice" class="text-sm text-text-muted">
                {{
                    $t(
                        'A “:settlement” type carries no price: no order, no invoice.',
                        {
                            settlement: settlementLabel(settlement),
                        },
                    )
                }}
            </p>

            <template v-if="priceDeclaration">
                <div class="grid gap-2">
                    <Label for="price-amount">{{ $t('Net amount') }}</Label>
                    <Input
                        id="price-amount"
                        v-model="priceDeclaration.unitAmountNet"
                        :disabled="termsFrozen"
                        :placeholder="'250.00'"
                    />
                </div>
                <div class="grid gap-2">
                    <Label for="price-tax">{{ $t('Tax class') }}</Label>
                    <NativeSelect
                        id="price-tax"
                        v-model="priceDeclaration.taxClass"
                        :disabled="termsFrozen"
                    >
                        <option
                            v-for="value in options.taxClass"
                            :key="value"
                            :value="value"
                        >
                            {{ taxClassLabel(value) }}
                        </option>
                    </NativeSelect>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'The class, not a rate — Commerce resolves the rate at settlement.',
                            )
                        }}
                    </p>
                </div>
                <div class="grid gap-2">
                    <Label for="price-display">{{ $t('Display') }}</Label>
                    <NativeSelect
                        id="price-display"
                        v-model="priceDeclaration.display"
                        :disabled="termsFrozen"
                    >
                        <option
                            v-for="value in options.priceDisplay"
                            :key="value"
                            :value="value"
                        >
                            {{ priceDisplayLabel(value) }}
                        </option>
                    </NativeSelect>
                </div>
            </template>

            <InputError :message="errors.priceDeclaration" />
        </CardContent>
    </Card>
</template>

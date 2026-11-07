<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
/**
 * Colour token, lucide symbol and sort order: what the picker and the editor
 * need to draw a category. One model per field, so the page keeps its own
 * `useForm`.
 */
const token = defineModel<Konventix.Resources.Data.ResourceTypeData['token']>(
    'token',
    { required: true },
);
const symbol = defineModel<string>('symbol', { required: true });
const sortOrder = defineModel<
    Konventix.Resources.Data.ResourceTypeData['sortOrder']
>('sortOrder', {
    required: true,
});

defineProps<{
    tokens: string[];
    errors: Partial<Record<string, string>>;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Appearance') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid gap-2">
                <Label for="category-token">{{ $t('Colour token') }}</Label>
                <div class="flex items-center gap-2">
                    <span
                        class="size-4 shrink-0 rounded-full border border-border"
                        :style="{
                            backgroundColor: `var(--${token})`,
                        }"
                        aria-hidden="true"
                    />
                    <NativeSelect
                        id="category-token"
                        v-model="token"
                        class="flex-1"
                    >
                        <option
                            v-for="value in tokens"
                            :key="value"
                            :value="value"
                        >
                            {{ value }}
                        </option>
                    </NativeSelect>
                </div>
                <InputError :message="errors.token" />
            </div>
            <div class="grid gap-2">
                <Label for="category-symbol">{{ $t('Symbol') }}</Label>
                <Input
                    id="category-symbol"
                    v-model="symbol"
                    :placeholder="$t('lucide icon key, e.g. armchair')"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Mandatory for the picker: a state is never told by colour alone.',
                        )
                    }}
                </p>
                <InputError :message="errors.symbol" />
            </div>
            <div class="grid gap-2">
                <Label for="category-order">{{ $t('Sort order') }}</Label>
                <Input
                    id="category-order"
                    v-model.number="sortOrder"
                    type="number"
                    min="0"
                />
                <InputError :message="errors.sortOrder" />
            </div>
        </CardContent>
    </Card>
</template>

<script setup lang="ts">
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
/**
 * The sales window as two wall clocks; the instant conversion stays with the
 * page's submit (#237).
 */
const salesStart = defineModel<string>('salesStart', { required: true });
const salesEnd = defineModel<string>('salesEnd', { required: true });

defineProps<{ errors: Partial<Record<string, string>> }>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Sales window') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'When this type may be bought. Leave a field empty for no bound — the start is inclusive, the end is not.',
                    )
                }}
            </p>

            <DateTimeField
                id="type-sales-start"
                v-model="salesStart"
                :label="$t('Sale starts')"
                :hint="
                    $t(
                        'Before this, the landing page announces the type instead of linking to it.',
                    )
                "
                :error="errors.salesStart"
            />

            <DateTimeField
                id="type-sales-end"
                v-model="salesEnd"
                :label="$t('Sale ends')"
                :hint="
                    $t(
                        'Must be after the start. After it, the type disappears from the landing page and a new submission is refused; a cart line already placed stays payable.',
                    )
                "
                :error="errors.salesEnd"
            />
        </CardContent>
    </Card>
</template>

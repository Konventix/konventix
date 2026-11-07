<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
/** The quotas a type draws on, as a set of ticked ids. */
const quotaIds = defineModel<string[]>('quotaIds', { required: true });

defineProps<{
    quotas: { id: string; name: string; capacity: number; consumed: number }[];
    errors: Partial<Record<string, string>>;
}>();

function toggleQuota(quotaId: string, checked: boolean): void {
    quotaIds.value = checked
        ? [...new Set([...quotaIds.value, quotaId])]
        : quotaIds.value.filter((id) => id !== quotaId);
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Quotas') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <p v-if="quotas.length === 0" class="text-sm text-text-muted">
                {{ $t('This brand has no quotas yet.') }}
            </p>

            <div
                v-for="quota in quotas"
                :key="quota.id"
                class="flex items-center gap-2"
            >
                <Checkbox
                    :id="`quota-${quota.id}`"
                    :model-value="quotaIds.includes(quota.id)"
                    @update:model-value="
                        (value: boolean | 'indeterminate') =>
                            toggleQuota(quota.id, value === true)
                    "
                />
                <Label
                    :for="`quota-${quota.id}`"
                    class="flex flex-1 justify-between gap-2"
                >
                    <span>{{ quota.name }}</span>
                    <span class="text-xs text-text-muted">
                        {{ quota.consumed }} / {{ quota.capacity }}
                    </span>
                </Label>
            </div>

            <InputError :message="errors.quotaIds" />
        </CardContent>
    </Card>
</template>

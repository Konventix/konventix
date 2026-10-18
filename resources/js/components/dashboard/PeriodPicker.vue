<script setup lang="ts">
import { ref, watch } from 'vue';
import DateField from '@/components/datetime/DateField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { DashboardPeriodQuery } from './period';

/**
 * The dashboard's period (#503, spec "Page"): last 30 days, 90 days, 12
 * months, or a custom range of calendar days. A preset applies at once; a
 * custom range on "Show period". The page puts the answer in its URL, so a
 * view can be shared. The zone the days are cut in is always said — "All
 * brands" across zones counts in UTC.
 */
const props = defineProps<{
    period: Konventix.Platform.Data.DashboardPeriodData;
}>();

const emit = defineEmits<{
    (e: 'change', query: DashboardPeriodQuery): void;
}>();

const preset = ref(props.period.preset);
const from = ref(props.period.from);
const to = ref(props.period.to);

watch(preset, (value) => {
    if (value !== 'custom') {
        emit('change', { period: value });
    }
});

function applyCustom(): void {
    emit('change', { period: 'custom', from: from.value, to: to.value });
}
</script>

<template>
    <div class="flex flex-wrap items-end gap-3">
        <div class="flex flex-col gap-1">
            <Label for="dashboard-period">{{ $t('Period') }}</Label>
            <NativeSelect id="dashboard-period" v-model="preset">
                <option value="30d">{{ $t('Last 30 days') }}</option>
                <option value="90d">{{ $t('Last 90 days') }}</option>
                <option value="12m">{{ $t('Last 12 months') }}</option>
                <option value="custom">{{ $t('Custom range') }}</option>
            </NativeSelect>
        </div>
        <template v-if="preset === 'custom'">
            <DateField
                id="dashboard-period-from"
                v-model="from"
                :label="$t('From')"
                :max="to"
            />
            <DateField
                id="dashboard-period-to"
                v-model="to"
                :label="$t('To')"
                :min="from"
            />
            <Button size="sm" data-test="period-apply" @click="applyCustom">
                {{ $t('Show period') }}
            </Button>
        </template>
        <p class="text-xs text-text-muted">
            {{ $t('Times in :zone', { zone: period.timezone }) }}
        </p>
    </div>
</template>

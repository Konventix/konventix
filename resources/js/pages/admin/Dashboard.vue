<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';

/**
 * The console's landing page composes its own counts with whatever modules
 * contribute to the `admin.dashboard` UI slot (ADR-0003 enforcement point 3),
 * the same way the per-event dashboard does: each contribution names its
 * component as a `<module>/<path>` string, resolved through
 * `lib/moduleComponents.ts`, so this page never imports a module's card.
 */
type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};

const props = defineProps<{
    operator: { name: string | null };
    // The active brand's name for a brand user (#163), null for an operator user.
    brandName: string | null;
    // null for a brand user (#163): operator-wide counts are not theirs.
    counts: { brands: number; pages: number } | null;
    slots: SlotContribution[];
    // Console dashboards (#503): rendered from Task 11b on.
    period: Konventix.Platform.Data.DashboardPeriodData;
    cards: Konventix.Platform.Data.DashboardCardData[];
    attentionOffered: boolean;
    // Deferred: undefined until the partial reload answers.
    attention?: Konventix.Platform.Data.AttentionItemData[];
}>();
</script>

<template>
    <Head :title="$t('Admin')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="operator.name ?? $t('Operator console')"
            :description="
                props.brandName
                    ? $t('Everything in :brand', { brand: props.brandName })
                    : $t('Everything the operator runs, across all brands')
            "
        />

        <div v-if="counts" class="grid gap-4 sm:grid-cols-2 lg:max-w-xl">
            <div class="rounded-xl border border-border p-4">
                <div class="text-3xl font-semibold">{{ counts.brands }}</div>
                <div class="text-sm text-text-muted">{{ $t('Brands') }}</div>
            </div>
            <div class="rounded-xl border border-border p-4">
                <div class="text-3xl font-semibold">{{ counts.pages }}</div>
                <div class="text-sm text-text-muted">
                    {{ $t('Static pages (all brands)') }}
                </div>
            </div>
        </div>

        <div class="grid gap-4 md:grid-cols-2">
            <template
                v-for="slot in slots"
                :key="`${slot.module}-${slot.component}`"
            >
                <component
                    :is="resolveRegisteredComponent(slot.component)"
                    v-if="resolveRegisteredComponent(slot.component)"
                    v-bind="slot.props"
                />
            </template>
        </div>
    </div>
</template>

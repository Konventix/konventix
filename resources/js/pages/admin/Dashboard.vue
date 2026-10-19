<script setup lang="ts">
import { Deferred, Head, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import AttentionList from '@/components/dashboard/AttentionList.vue';
import DashboardZone from '@/components/dashboard/DashboardZone.vue';
import { periodQuery, periodQueryString } from '@/components/dashboard/period';
import type { DashboardPeriodQuery } from '@/components/dashboard/period';
import PeriodPicker from '@/components/dashboard/PeriodPicker.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { dashboard } from '@/routes/admin';

/**
 * The console dashboard (#503, spec "Page"): on top what needs attention
 * now, below the trends over a chosen period. Zones in fixed order —
 * operator, needs attention, next event, trends, community & reach — each
 * holding the module cards the viewer may read (`cards`, filtered by the
 * server on the card's Query). Cards are module components resolved by
 * name (`lib/moduleComponents.ts`) that fetch their own figures, so this
 * page never imports a module's card.
 *
 * The operator zone keeps today's count tiles and the `admin.dashboard`
 * slot contributions (`DiagnosticsCard`) until 0.31.0 (addendum §7).
 */
type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};

type Card = Konventix.Platform.Data.DashboardCardData;

const props = defineProps<{
    operator: { name: string | null };
    // The active brand's name for a brand user (#163), null for an operator user.
    brandName: string | null;
    // null for a brand user (#163): operator-wide counts are not theirs.
    counts: { brands: number; pages: number } | null;
    slots: SlotContribution[];
    period: Konventix.Platform.Data.DashboardPeriodData;
    cards: Card[];
    attentionOffered: boolean;
    // Deferred: undefined until the partial reload answers.
    attention?: Konventix.Platform.Data.AttentionItemData[];
}>();

const queryString = computed(() =>
    periodQueryString(periodQuery(props.period)),
);

function cardsIn(zone: string): Card[] {
    return props.cards.filter((card) => card.zone === zone);
}

const showsPeriod = computed(() =>
    props.cards.some(
        (card) => card.zone === 'trends' || card.zone === 'community',
    ),
);
const showsOperatorZone = computed(
    () => props.counts !== null || cardsIn('operator').length > 0,
);

function changePeriod(query: DashboardPeriodQuery): void {
    router.get(dashboard({ query }).url, {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('Admin')" />

    <div class="flex flex-col gap-8">
        <AdminPageHeader
            :title="operator.name ?? $t('Operator console')"
            :description="
                props.brandName
                    ? $t('Everything in :brand', { brand: props.brandName })
                    : $t('Everything the operator runs, across all brands')
            "
        >
            <PeriodPicker
                v-if="showsPeriod"
                :period="period"
                @change="changePeriod"
            />
        </AdminPageHeader>

        <section
            v-if="showsOperatorZone"
            aria-labelledby="dashboard-zone-operator"
            class="flex flex-col gap-4"
        >
            <h2
                id="dashboard-zone-operator"
                class="text-lg font-semibold text-text"
            >
                {{ $t('Operator') }}
            </h2>

            <div
                v-if="counts"
                class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:max-w-xl"
            >
                <div class="rounded-xl border border-border p-4">
                    <div class="text-3xl font-semibold">
                        {{ counts.brands }}
                    </div>
                    <div class="text-sm text-text-muted">
                        {{ $t('Brands') }}
                    </div>
                </div>
                <div class="rounded-xl border border-border p-4">
                    <div class="text-3xl font-semibold">{{ counts.pages }}</div>
                    <div class="text-sm text-text-muted">
                        {{ $t('Static pages (all brands)') }}
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <template v-for="card in cardsIn('operator')" :key="card.key">
                    <component
                        :is="resolveRegisteredComponent(card.component)"
                        v-if="resolveRegisteredComponent(card.component)"
                        :endpoint="card.url"
                        :period="queryString"
                        :live="card.live"
                    />
                </template>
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
        </section>

        <section
            v-if="attentionOffered"
            aria-labelledby="dashboard-zone-attention"
            class="flex flex-col gap-4"
        >
            <h2
                id="dashboard-zone-attention"
                class="text-lg font-semibold text-text"
            >
                {{ $t('Needs attention') }}
            </h2>
            <Deferred data="attention">
                <template #fallback>
                    <div class="flex flex-col gap-2">
                        <Skeleton class="h-14 w-full" />
                        <Skeleton class="h-14 w-full" />
                    </div>
                </template>
                <AttentionList :items="attention ?? []" />
            </Deferred>
        </section>

        <DashboardZone
            zone="next-event"
            :title="$t('Next event')"
            :cards="cardsIn('next-event')"
            :period="queryString"
        />
        <DashboardZone
            zone="trends"
            :title="$t('Trends')"
            :cards="cardsIn('trends')"
            :period="queryString"
        />
        <DashboardZone
            zone="community"
            :title="$t('Community & reach')"
            :cards="cardsIn('community')"
            :period="queryString"
        />

        <div
            v-if="!showsOperatorZone"
            class="grid grid-cols-1 gap-4 md:grid-cols-2"
        >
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

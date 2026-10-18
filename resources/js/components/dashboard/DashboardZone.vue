<script setup lang="ts">
import { resolveRegisteredComponent } from '@/lib/moduleComponents';

/**
 * One zone of the console dashboard (#503): a heading and the module cards
 * registered for it, each resolved by name and handed its endpoint, the
 * page's period and whether it is live. A zone without a card renders
 * nothing (spec "Zones").
 */
defineProps<{
    zone: string;
    title: string;
    cards: Konventix.Platform.Data.DashboardCardData[];
    period: string;
}>();
</script>

<template>
    <section
        v-if="cards.length"
        :aria-labelledby="`dashboard-zone-${zone}`"
        class="flex flex-col gap-4"
    >
        <h2
            :id="`dashboard-zone-${zone}`"
            class="text-lg font-semibold text-text"
        >
            {{ title }}
        </h2>
        <div class="grid gap-4 md:grid-cols-2">
            <template v-for="card in cards" :key="card.key">
                <component
                    :is="resolveRegisteredComponent(card.component)"
                    v-if="resolveRegisteredComponent(card.component)"
                    :endpoint="card.url"
                    :period="period"
                    :live="card.live"
                />
            </template>
        </div>
    </section>
</template>

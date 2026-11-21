<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import PublicSeatplanBlock from '../../components/blocks/PublicSeatplanBlock.vue';

/**
 * An event's published seat plans on a page of their own (#815), reached from
 * a match page's "where do the players sit" link: each plan is the
 * `public-seatplan` block, read-only, with the seats of the handles the link
 * names ringed. The block decides what a handle may light up — only a seat the
 * plan already names (ADR-0089) — so this page shows nothing a visitor of the
 * plan would not see; the handles in the URL are the ones the match's team
 * pages show anyway (ADR-0065).
 */
const props = defineProps<{
    plans: Konventix.Resources.Data.PublicSeatplanResolvedData[];
    highlightHandles: string[];
}>();
</script>

<template>
    <Head :title="$t('Seating plan')" />

    <div
        class="mx-auto flex w-full max-w-5xl flex-col gap-8 px-4 py-6"
        data-event-seatplan-page
    >
        <Heading as="h1" :title="$t('Seating plan')" />

        <PublicSeatplanBlock
            v-for="plan in props.plans"
            :key="plan.planUrl ?? ''"
            v-bind="plan"
            :highlight-handles="props.highlightHandles"
        />
    </div>
</template>

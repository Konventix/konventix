<script setup lang="ts">
import { computed, useId } from 'vue';
import SponsorLogo from '@/components/SponsorLogo.vue';

/**
 * The "Sponsors" page block (event sponsors design §5): the active sponsors
 * of the stored list, in its order — resolved by `SponsorsBlock::resolve()`
 * on the server. Renders nothing when none of them is active.
 */
const props = defineProps<{
    heading: string | null;
    logoSize: Konventix.Sponsoring.Enums.SponsorLogoSize;
    sponsors: Konventix.Sponsoring.Data.PublicSponsorData[];
}>();

const headingId = useId();

const sizeClass = computed(() =>
    props.logoSize === 'large'
        ? 'h-16 max-w-56 md:h-24 md:max-w-72'
        : 'h-12 max-w-40 md:h-14 md:max-w-48',
);
</script>

<template>
    <section
        v-if="props.sponsors.length > 0"
        class="flex flex-col gap-6"
        :aria-labelledby="props.heading ? headingId : undefined"
    >
        <h2
            v-if="props.heading"
            :id="headingId"
            class="text-2xl font-semibold text-text"
        >
            {{ props.heading }}
        </h2>
        <ul class="flex flex-wrap items-center justify-center gap-x-10 gap-y-6">
            <li v-for="sponsor in props.sponsors" :key="sponsor.id">
                <SponsorLogo :sponsor="sponsor" :size-class="sizeClass" />
            </li>
        </ul>
    </section>
</template>

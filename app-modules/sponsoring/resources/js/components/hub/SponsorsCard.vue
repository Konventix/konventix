<script setup lang="ts">
import SponsorLogo from '@/components/SponsorLogo.vue';

/**
 * The live hub's Sponsors card (event sponsors design §5 "Hub card"): the
 * props are `SponsorsCardData`'s fields, spread onto this component by the
 * hub shell. Logos at most 48 px high on a phone and 64 px from `md` on;
 * the card is never empty — the server withdraws it instead.
 */
type Props = {
    sponsors: Konventix.Sponsoring.Data.PublicSponsorData[];
};

const props = defineProps<Props>();
</script>

<template>
    <ul class="flex flex-wrap items-center gap-x-6 gap-y-4">
        <li v-for="sponsor in props.sponsors" :key="sponsor.id">
            <SponsorLogo
                :sponsor="sponsor"
                size-class="h-12 max-w-40 md:h-16 md:max-w-48"
            />
        </li>
    </ul>
</template>

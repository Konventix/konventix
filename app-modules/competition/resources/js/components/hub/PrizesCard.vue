<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import SponsorLogo from '@/components/SponsorLogo.vue';

/**
 * The live hub's "Prizes" card (competition sponsors and prizes design §5):
 * the props are `PrizesCardData`'s fields, spread by the hub shell. Each
 * competition with its compact prize list — placement, prize, a small
 * sponsor logo — and a link to its page. Never empty: the server withdraws
 * the card instead.
 */
const props = defineProps<{
    competitions: Konventix.Competition.Data.PrizesCardCompetitionData[];
}>();
</script>

<template>
    <ul class="flex min-w-0 flex-col gap-4">
        <li
            v-for="competition in props.competitions"
            :key="competition.url || competition.name"
            class="flex min-w-0 flex-col gap-2"
        >
            <Link
                v-if="competition.url"
                :href="competition.url"
                class="font-medium break-words text-text underline underline-offset-4"
            >
                {{ competition.name }}
            </Link>
            <span v-else class="font-medium break-words text-text">{{
                competition.name
            }}</span>
            <ul class="flex flex-col gap-1 text-sm">
                <li
                    v-for="prize in competition.prizes"
                    :key="prize.id"
                    class="flex flex-wrap items-center gap-2"
                >
                    <span
                        class="max-w-full min-w-0 rounded-controls-pill bg-subtle px-2 py-0.5 text-xs font-medium break-words text-text"
                    >
                        {{ prize.placement }}
                    </span>
                    <span class="min-w-0 break-words text-text">{{
                        prize.prize
                    }}</span>
                    <SponsorLogo
                        v-if="prize.sponsor"
                        :sponsor="prize.sponsor"
                        size-class="h-5 max-w-20"
                    />
                </li>
            </ul>
        </li>
    </ul>
</template>

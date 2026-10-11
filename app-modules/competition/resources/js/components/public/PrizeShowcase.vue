<script setup lang="ts">
import { useId } from 'vue';
import SponsorLogo from '@/components/SponsorLogo.vue';

/**
 * One competition's prizes and sponsors (competition sponsors and prizes
 * design §5): prize cards in the organizer's order — placement badge, prize,
 * description, picture, "Provided by" with the sponsor's logo when that
 * sponsor is shown — then a "Sponsored by" logo row. The competition page
 * and the "Competition prizes" block both render it. Nothing renders when
 * there is nothing to show. The prize text is the organizer's plain text,
 * rendered as text (no `v-html`).
 */
const props = defineProps<{
    prizes: Konventix.Competition.Data.PrizeData[];
    sponsors: Konventix.Platform.Data.SponsorDisplayData[];
}>();

const prizesHeadingId = useId();
const sponsorsHeadingId = useId();
</script>

<template>
    <div
        v-if="props.prizes.length > 0 || props.sponsors.length > 0"
        class="flex flex-col gap-6"
    >
        <section
            v-if="props.prizes.length > 0"
            class="flex flex-col gap-3"
            :aria-labelledby="prizesHeadingId"
        >
            <h2 :id="prizesHeadingId" class="text-lg font-medium text-text">
                {{ $t('Prizes') }}
            </h2>
            <ol class="grid grid-cols-[minmax(0,1fr)] gap-3 sm:grid-cols-2">
                <li
                    v-for="prize in props.prizes"
                    :key="prize.id"
                    class="flex min-w-0 flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 break-words shadow-surfaces-flat"
                >
                    <img
                        v-if="prize.imageUrl"
                        :src="prize.imageUrl"
                        :alt="prize.prize"
                        loading="lazy"
                        class="h-32 w-full rounded-controls-sm object-cover"
                    />
                    <span
                        class="max-w-full self-start rounded-controls-pill bg-subtle px-2 py-0.5 text-xs font-medium break-words text-text"
                    >
                        {{ prize.placement }}
                    </span>
                    <p class="text-base font-medium break-words text-text">
                        {{ prize.prize }}
                    </p>
                    <p
                        v-if="prize.description"
                        class="text-sm break-words whitespace-pre-line text-text-muted"
                    >
                        {{ prize.description }}
                    </p>
                    <div
                        v-if="prize.sponsor"
                        class="flex flex-wrap items-center gap-2 text-sm text-text-muted"
                    >
                        <span>{{ $t('Provided by') }}</span>
                        <SponsorLogo
                            :sponsor="prize.sponsor"
                            size-class="h-8 max-w-28"
                        />
                    </div>
                </li>
            </ol>
        </section>

        <section
            v-if="props.sponsors.length > 0"
            class="flex flex-col gap-3"
            :aria-labelledby="sponsorsHeadingId"
        >
            <h2 :id="sponsorsHeadingId" class="text-lg font-medium text-text">
                {{ $t('Sponsored by') }}
            </h2>
            <ul class="flex flex-wrap items-center gap-x-8 gap-y-4">
                <li v-for="sponsor in props.sponsors" :key="sponsor.id">
                    <SponsorLogo
                        :sponsor="sponsor"
                        size-class="h-12 max-w-40 md:h-14 md:max-w-48"
                    />
                </li>
            </ul>
        </section>
    </div>
</template>

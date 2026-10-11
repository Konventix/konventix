<script setup lang="ts">
import { useId } from 'vue';
import SponsorLogo from '@/components/SponsorLogo.vue';

/**
 * Sponsoring's contribution to Event's `event.landing.after` slot (event
 * sponsors design §5 "Event page"): the event's visible sponsors in its
 * order, larger than on the hub, each with its name under the logo. The
 * name is `aria-hidden` because the logo link already carries it as alt
 * text. Nothing renders when the list is empty.
 */
const props = defineProps<{
    sponsors: Konventix.Sponsoring.Data.PublicSponsorData[];
}>();

const headingId = useId();
</script>

<template>
    <section
        v-if="props.sponsors.length > 0"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
    >
        <h2 :id="headingId" class="text-lg font-medium">
            {{ $t('Sponsors') }}
        </h2>

        <ul class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
            <li
                v-for="sponsor in props.sponsors"
                :key="sponsor.id"
                class="flex flex-col items-center gap-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 text-center shadow-surfaces-flat"
            >
                <SponsorLogo
                    :sponsor="sponsor"
                    size-class="h-16 max-w-full sm:h-20"
                />
                <span class="text-sm text-text-muted" aria-hidden="true">
                    {{ sponsor.name }}
                </span>
            </li>
        </ul>
    </section>
</template>

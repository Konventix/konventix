<script setup lang="ts">
/**
 * One sponsor's logo as the link to its website — the one way every public
 * surface draws a sponsor (event sponsors design §5, D-SPO-09): a new tab
 * with `rel="noopener noreferrer"`, the sponsor's name as the image's alt
 * text, and a screen-reader note that a tab opens.
 *
 * Light and dark logos are swapped by CSS like `AppLogo.vue`, so the right
 * one is in the server-rendered markup before hydration and never flashes;
 * a sponsor without a dark logo wears the light one in both themes. The
 * logo keeps its aspect ratio: the caller's `sizeClass` fixes the height
 * and caps the width (`h-12 max-w-40 md:h-16`), the width follows.
 */
type Props = {
    sponsor: Konventix.Sponsoring.Data.PublicSponsorData;
    sizeClass: string;
};

const props = defineProps<Props>();
</script>

<template>
    <a
        :href="props.sponsor.url"
        target="_blank"
        rel="noopener noreferrer"
        class="inline-flex items-center rounded-controls-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
    >
        <img
            :src="props.sponsor.logoUrl"
            :alt="props.sponsor.name"
            loading="lazy"
            class="w-auto object-contain"
            :class="[
                props.sizeClass,
                { 'dark:hidden': props.sponsor.logoDarkUrl },
            ]"
        />
        <img
            v-if="props.sponsor.logoDarkUrl"
            :src="props.sponsor.logoDarkUrl"
            :alt="props.sponsor.name"
            loading="lazy"
            class="hidden w-auto object-contain dark:block"
            :class="props.sizeClass"
        />
        <span class="sr-only">{{ $t('(opens in a new tab)') }}</span>
    </a>
</template>

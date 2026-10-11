<script setup lang="ts">
import { ExternalLink } from '@lucide/vue';
import SponsorLogo from '@/components/SponsorLogo.vue';
import { Button } from '@/components/ui/button';

/**
 * The "Sponsor Hero" page block (event sponsors design D-SPO-07): the
 * sponsor's large logo beside the headline (the sponsor's name when none
 * was set) and the text (the block's own, else the sponsor's description,
 * rendered server-side with raw HTML stripped), and a "Visit website"
 * button. Stacks on phones; renders nothing when the sponsor is inactive.
 */
const props = defineProps<{
    found: boolean;
    headline: string | null;
    textHtml: string | null;
    sponsor: Konventix.Sponsoring.Data.PublicSponsorData | null;
}>();
</script>

<template>
    <section
        v-if="props.found && props.sponsor"
        class="grid items-center gap-8 rounded-surfaces-hero edge-surfaces border-border bg-surface-raised p-6 shadow-surfaces-flat md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] md:p-10"
    >
        <div class="flex justify-center">
            <SponsorLogo
                :sponsor="props.sponsor"
                size-class="h-24 max-w-full md:h-32"
            />
        </div>
        <div class="flex flex-col gap-4">
            <h2 class="text-2xl font-semibold text-text">
                {{ props.headline ?? props.sponsor.name }}
            </h2>
            <!-- Rendered server-side by SponsorMarkdown, which strips raw HTML. -->
            <!-- eslint-disable-next-line vue/no-v-html -->
            <div
                v-if="props.textHtml"
                class="sponsor-text text-text"
                v-html="props.textHtml"
            />
            <div>
                <Button as-child>
                    <a
                        :href="props.sponsor.url"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        {{ $t('Visit website')
                        }}<span class="sr-only">
                            {{
                                $t('– :name (opens in a new tab)', {
                                    name: props.sponsor.name,
                                })
                            }}</span
                        >
                        <ExternalLink class="size-4" aria-hidden="true" />
                    </a>
                </Button>
            </div>
        </div>
    </section>
</template>

<style scoped>
.sponsor-text :deep(p + p) {
    margin-top: 0.75rem;
}

.sponsor-text :deep(a) {
    text-decoration: underline;
}
</style>

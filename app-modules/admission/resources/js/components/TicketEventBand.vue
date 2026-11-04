<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CalendarDays, MapPin } from '@lucide/vue';
import { computed, useId } from 'vue';
import ResponsiveImage from '@/components/ResponsiveImage.vue';
import { formatEventRange } from '@/lib/datetime';
import { show as showEvent } from '@/routes/event';

/**
 * The top of the ticket (#292 §4.5): the event's name over its banner when
 * it has one, otherwise over the brand's accent. A gradient scrim keeps
 * the name legible on any picture in either theme — the fixed `scrim`
 * token, not `surface-inverted`, which turns white in dark mode and washed
 * the text out (2026-10-14); the picture itself is a real `<img>`
 * underneath, so it has alt text and prints.
 *
 * With an `eventSlug` the whole band is one `<Link>` to the event's landing
 * page (the house pattern of `event/Index.vue`), one tab stop named by the
 * heading; without one it is a plain block.
 *
 * The event's time arrives as ISO 8601 instants plus the event's zone
 * (ADR-0027) and is worded on the event's own clock in the reader's language
 * by `formatEventRange()`, which names the zone only to a reader whose clock
 * differs (ADR-0088). The PDF words the same time server-side.
 */
const props = defineProps<{
    eventName: string | null;
    eventSlug: string | null;
    eventStartsAt: string | null;
    eventEndsAt: string | null;
    eventTimezone: string | null;
    venueLabel: string | null;
    bannerUrl: string | null;
    bannerAlt: string | null;
    bannerSrcset?: string | null;
}>();

const when = computed(() =>
    props.eventStartsAt === null
        ? null
        : formatEventRange(
              props.eventStartsAt,
              props.eventEndsAt,
              props.eventTimezone,
          ),
);

const headingId = useId();

const linkAttributes = computed(() =>
    props.eventSlug
        ? {
              href: showEvent(props.eventSlug).url,
              'aria-labelledby': headingId,
          }
        : {},
);
</script>

<template>
    <header
        class="relative overflow-hidden rounded-t-surfaces-hero bg-accent text-on-accent"
    >
        <component
            :is="props.eventSlug ? Link : 'div'"
            v-bind="linkAttributes"
            class="relative block"
            :class="props.bannerUrl ? 'min-h-48' : 'min-h-28'"
        >
            <ResponsiveImage
                v-if="props.bannerUrl"
                :src="props.bannerUrl"
                :srcset="props.bannerSrcset"
                sizes="(min-width: 768px) 672px, 100vw"
                priority
                :alt="props.bannerAlt ?? props.eventName ?? ''"
                class="absolute inset-0 size-full object-cover"
            />
            <div
                v-if="props.bannerUrl"
                class="absolute inset-0 bg-gradient-to-t from-scrim/85 via-scrim/50 to-scrim/15"
                aria-hidden="true"
            />
            <div
                class="relative flex h-full flex-col justify-end gap-1 p-5"
                :class="props.bannerUrl ? 'text-on-scrim' : ''"
            >
                <h1
                    :id="headingId"
                    class="text-2xl leading-tight font-semibold"
                >
                    {{ props.eventName ?? $t('Your event') }}
                </h1>
                <p
                    v-if="when"
                    class="flex items-center gap-2 text-sm opacity-90"
                >
                    <CalendarDays class="size-4 shrink-0" aria-hidden="true" />
                    {{ when }}
                </p>
                <p
                    v-if="props.venueLabel"
                    class="flex items-center gap-2 text-sm opacity-90"
                >
                    <MapPin class="size-4 shrink-0" aria-hidden="true" />
                    {{ props.venueLabel }}
                </p>
            </div>
        </component>
    </header>
</template>

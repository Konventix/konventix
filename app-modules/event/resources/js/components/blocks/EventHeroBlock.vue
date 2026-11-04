<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, useId } from 'vue';
import ResponsiveImage from '@/components/ResponsiveImage.vue';
import { formatEventRange } from '@/lib/datetime';
import { show as showEvent } from '@/routes/event';
import EventCapacityBar from '../EventCapacityBar.vue';

/**
 * Props are resolved server-side by
 * `Konventix\Event\Blocks\EventHeroBlock::resolve()`. `startsAt`/`endsAt`
 * are the organizer's wall clock (ADR-0027) sent as ISO 8601 instants in
 * `timezone`; `formatEventRange()` words them on the event's own clock in the
 * reader's language and names the zone only to a reader whose clock differs
 * (ADR-0088).
 *
 * `slug` is set only when the event is visible on its landing page; then the
 * whole hero is one `<Link>` to it (the house pattern of `event/Index.vue`),
 * one tab stop named by its heading. Otherwise it stays a plain section — a
 * draft's landing page would 404.
 *
 * With a banner the hero is the ticket band's picture (`TicketEventBand`):
 * the image underneath, the fixed dark scrim over it, the text on top in
 * `on-scrim` — readable in either theme. Without one it is the plain card.
 *
 * `capacityPercent` (D-EVT-16) is set only when the block's "Show capacity"
 * switch is on and Registration has figures: then the hero ends with the
 * seats-taken bar, in either variant. Null (the default, and every block that
 * predates the switch) draws none.
 */
const props = defineProps<{
    found: boolean;
    name: string | null;
    startsAt: string | null;
    endsAt: string | null;
    timezone: string | null;
    venueCity: string | null;
    slug: string | null;
    bannerUrl?: string | null;
    bannerAlt?: string | null;
    bannerSrcset?: string | null;
    capacityPercent?: number | null;
}>();

const whenLabel = computed(() =>
    props.startsAt
        ? formatEventRange(props.startsAt, props.endsAt, props.timezone)
        : null,
);

const headingId = useId();

const linkAttributes = computed(() =>
    props.slug
        ? { href: showEvent(props.slug).url, 'aria-labelledby': headingId }
        : {},
);
</script>

<template>
    <component
        :is="slug ? Link : 'section'"
        v-if="found && bannerUrl"
        v-bind="linkAttributes"
        class="relative block min-h-64 overflow-hidden rounded-surfaces edge-surfaces border-border shadow-surfaces-flat"
        :class="slug ? 'transition hover:border-accent' : ''"
    >
        <!-- The hero is the page's largest paint (#653): high priority, never
             lazy, and a width-matched variant instead of the original. -->
        <ResponsiveImage
            :src="bannerUrl"
            :srcset="bannerSrcset"
            sizes="(min-width: 1024px) 960px, 100vw"
            :alt="bannerAlt ?? name ?? ''"
            priority
            class="absolute inset-0 size-full object-cover"
        />
        <div
            class="absolute inset-0 bg-gradient-to-t from-scrim/85 via-scrim/50 to-scrim/15"
            aria-hidden="true"
        />
        <div
            class="relative flex min-h-64 flex-col justify-end p-6 text-on-scrim"
        >
            <h2 :id="headingId" class="text-3xl font-semibold">
                {{ name }}
            </h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-xs tracking-wide uppercase opacity-80">
                        {{ $t('When') }}
                    </dt>
                    <dd class="mt-1 text-sm">
                        {{ whenLabel }}
                    </dd>
                </div>
                <div v-if="venueCity">
                    <dt class="text-xs tracking-wide uppercase opacity-80">
                        {{ $t('Where') }}
                    </dt>
                    <dd class="mt-1 text-sm">{{ venueCity }}</dd>
                </div>
            </dl>
            <EventCapacityBar
                v-if="capacityPercent != null"
                :percent="capacityPercent"
                over-banner
            />
        </div>
    </component>
    <component
        :is="slug ? Link : 'section'"
        v-else-if="found"
        v-bind="linkAttributes"
        class="block rounded-surfaces edge-surfaces border-border bg-surface-raised p-6 shadow-surfaces-flat"
        :class="slug ? 'transition hover:border-accent' : ''"
    >
        <h2 :id="headingId" class="text-2xl font-semibold text-text">
            {{ name }}
        </h2>
        <dl class="mt-4 grid gap-4 sm:grid-cols-2">
            <div>
                <dt class="text-xs tracking-wide text-text-muted uppercase">
                    {{ $t('When') }}
                </dt>
                <dd class="mt-1 text-sm text-text">
                    {{ whenLabel }}
                </dd>
            </div>
            <div v-if="venueCity">
                <dt class="text-xs tracking-wide text-text-muted uppercase">
                    {{ $t('Where') }}
                </dt>
                <dd class="mt-1 text-sm text-text">{{ venueCity }}</dd>
            </div>
        </dl>
        <EventCapacityBar
            v-if="capacityPercent != null"
            :percent="capacityPercent"
        />
    </component>
</template>

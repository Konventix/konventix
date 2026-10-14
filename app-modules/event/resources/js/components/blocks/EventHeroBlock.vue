<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, useId } from 'vue';
import { show as showEvent } from '@/routes/event';

/**
 * Props are resolved server-side by
 * `Konventix\Event\Blocks\EventHeroBlock::resolve()`. `startsAt`/`endsAt`
 * are wall-clock strings (`Y-m-d H:i:s`), not instants (ADR-0027) — they are
 * formatted here as plain text, never through `new Date(...)`, which would
 * silently reinterpret them in the visitor's browser timezone.
 *
 * `slug` is set only when the event is visible on its landing page; then the
 * whole hero is one `<Link>` to it (the house pattern of `event/Index.vue`),
 * one tab stop named by its heading. Otherwise it stays a plain section — a
 * draft's landing page would 404.
 *
 * With a banner the hero is the ticket band's picture (`TicketEventBand`):
 * the image underneath, the fixed dark scrim over it, the text on top in
 * `on-scrim` — readable in either theme. Without one it is the plain card.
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
}>();

function formatWallClock(value: string | null): string | null {
    if (!value) {
        return null;
    }

    const [datePart, timePart] = value.split(' ');
    const [year, month, day] = datePart.split('-');

    return `${day}.${month}.${year}, ${timePart?.slice(0, 5)}`;
}

const startsLabel = computed(() => formatWallClock(props.startsAt));
const endsLabel = computed(() => formatWallClock(props.endsAt));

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
        <img
            :src="bannerUrl"
            :alt="bannerAlt ?? name ?? ''"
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
                        {{ startsLabel
                        }}<template v-if="endsLabel">
                            – {{ endsLabel }}</template
                        >
                        <span v-if="timezone" class="opacity-80">
                            ({{ timezone }})</span
                        >
                    </dd>
                </div>
                <div v-if="venueCity">
                    <dt class="text-xs tracking-wide uppercase opacity-80">
                        {{ $t('Where') }}
                    </dt>
                    <dd class="mt-1 text-sm">{{ venueCity }}</dd>
                </div>
            </dl>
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
                    {{ startsLabel
                    }}<template v-if="endsLabel"> – {{ endsLabel }}</template>
                    <span v-if="timezone" class="text-text-muted">
                        ({{ timezone }})</span
                    >
                </dd>
            </div>
            <div v-if="venueCity">
                <dt class="text-xs tracking-wide text-text-muted uppercase">
                    {{ $t('Where') }}
                </dt>
                <dd class="mt-1 text-sm text-text">{{ venueCity }}</dd>
            </div>
        </dl>
    </component>
</template>

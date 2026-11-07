<script setup lang="ts">
import { ExternalLink } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import { detectMapPlatform, mainMapLink, mapChoices } from '../lib/mapLinks';
import type { MapPlatform } from '../lib/mapLinks';

/**
 * "Open in maps" for one place on the public venue page (D-EVT-18): the
 * venue's entrance, a parking spot, a loading zone.
 *
 * The main link depends on the device — the system app picker through a
 * `geo:` link on Android, Apple Maps on iOS, OpenStreetMap in a new tab on a
 * desktop. The device is told by the browser after the page is mounted; the
 * server-rendered link, and the one a visitor without JavaScript gets, is
 * OpenStreetMap. "Open with …" lists OpenStreetMap, Google Maps and Apple
 * Maps on every device, in a native `<details>` so it opens without
 * JavaScript and by keyboard.
 *
 * Every link is a plain anchor built by the server. Nothing is fetched and no
 * script or image comes from a map provider, so none of them receives a
 * request — or the coordinates — until the person picks one.
 */
const props = withDefaults(
    defineProps<{
        links: Konventix.Event.Data.MapLinksData;
        /** Names the place for a screen reader when the page lists several; null for the venue itself. */
        placeName?: string | null;
    }>(),
    { placeName: null },
);

const platform = ref<MapPlatform>('other');

onMounted(() => {
    platform.value = detectMapPlatform(navigator);
});

const main = computed(() => mainMapLink(props.links, platform.value));

const choices = computed(() => {
    const labels = {
        openStreetMap: trans('OpenStreetMap'),
        googleMaps: trans('Google Maps'),
        appleMaps: trans('Apple Maps'),
    };

    return mapChoices(props.links).map((choice) => ({
        ...choice,
        label: labels[choice.key],
    }));
});

/** What a screen reader hears after the link text: which place, and where the link goes. */
function hint(newTab: boolean): string {
    const place = props.placeName;

    if (newTab) {
        return place
            ? trans('for :place (opens in a new tab)', { place })
            : trans('(opens in a new tab)');
    }

    return place
        ? trans('for :place (opens your maps app)', { place })
        : trans('(opens your maps app)');
}
</script>

<template>
    <div class="flex flex-col gap-1 text-sm">
        <a
            :href="main.href"
            :target="main.newTab ? '_blank' : undefined"
            :rel="main.newTab ? 'noopener noreferrer' : undefined"
            class="flex w-fit items-center gap-1 text-accent hover:underline"
        >
            {{ trans('Open in maps') }}
            <ExternalLink
                v-if="main.newTab"
                class="size-3.5"
                aria-hidden="true"
            />
            <span class="sr-only">{{ hint(main.newTab) }}</span>
        </a>

        <details class="w-fit">
            <summary
                class="cursor-pointer rounded-controls-sm text-accent hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            >
                {{ trans('Open with …') }}
                <span v-if="props.placeName" class="sr-only">
                    {{ trans('for :place', { place: props.placeName }) }}
                </span>
            </summary>
            <ul class="mt-1 flex flex-col gap-1 border-l border-border pl-3">
                <li v-for="choice in choices" :key="choice.key">
                    <a
                        :href="choice.href"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="flex w-fit items-center gap-1 text-accent hover:underline"
                    >
                        {{ choice.label }}
                        <ExternalLink class="size-3.5" aria-hidden="true" />
                        <span class="sr-only">{{ hint(true) }}</span>
                    </a>
                </li>
            </ul>
        </details>
    </div>
</template>

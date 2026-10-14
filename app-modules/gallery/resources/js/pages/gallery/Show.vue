<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { Button } from '@/components/ui/button';
import { sendJson } from '@/lib/interactions/request';
import { images as galleryImages, show as showGallery } from '@/routes/gallery';
import ExpandedImage from '../../components/ExpandedImage.vue';
import GalleryGrid from '../../components/GalleryGrid.vue';
import { actionForKey, keyBelongsElsewhere } from '../../lib/galleryNav';

/**
 * One gallery (spec §6, D-GAL-07): pr0gramm's layout and interaction —
 * dense square grid, the picked image opens in a full-width panel under
 * its row, comments under the image — in the brand's own theme. Opening,
 * stepping and closing are Inertia visits that load only `expanded`, so
 * the URL is the image's, Back closes the panel, and a reload or a shared
 * link renders the same state on the server.
 */
type Page = Konventix.Gallery.Data.GalleryImagePageData;
type Image = Konventix.Gallery.Data.GalleryImageData;

const props = defineProps<{
    gallery: Konventix.Gallery.Data.GalleryHeaderData;
    images: Page;
    expanded: Konventix.Gallery.Data.ExpandedImageData | null;
    openGraph: Konventix.Gallery.Data.OpenGraphData | null;
}>();

const loaded = ref<Image[]>([...props.images.images]);
const nextCursor = ref(props.images.nextCursor);
const loading = ref(false);
const announcement = ref('');
const lastThumb = ref<string | null>(props.expanded?.image.id ?? null);
const modal = ref(false);
const sentinel = ref<HTMLElement | null>(null);
let observer: IntersectionObserver | null = null;

watch(
    () => props.expanded,
    async (current) => {
        if (current !== null) {
            announcement.value = trans('Image :n of :total', {
                n: String(current.image.position),
                total: String(current.total),
            });
            lastThumb.value = current.image.id;
        } else {
            announcement.value = '';

            if (lastThumb.value) {
                await nextTick();
                document.getElementById(`thumb-${lastThumb.value}`)?.focus();
            }
        }
    },
);

const visitOptions = {
    only: ['expanded', 'openGraph'],
    preserveState: true,
    preserveScroll: true,
};

/** Opening from the closed grid pushes; stepping replaces, so Back closes. */
function open(id: string | null): void {
    if (id === null) {
        return;
    }

    router.visit(showGallery({ slug: props.gallery.slug, image: id }).url, {
        ...visitOptions,
        replace: props.expanded !== null,
    });
}

function close(): void {
    router.visit(showGallery({ slug: props.gallery.slug }).url, visitOptions);
}

/** The observer reports changes only: look again after the page grew. */
async function rewatch(): Promise<void> {
    await nextTick();

    if (observer !== null && sentinel.value !== null) {
        observer.unobserve(sentinel.value);
        observer.observe(sentinel.value);
    }
}

async function loadMore(): Promise<void> {
    if (nextCursor.value === null || loading.value) {
        return;
    }

    loading.value = true;
    const answer = await sendJson<Page>(
        galleryImages(
            { slug: props.gallery.slug },
            { query: { cursor: nextCursor.value } },
        ).url,
        'get',
    );
    loading.value = false;

    if (answer.ok) {
        rewatch();
        const known = new Set(loaded.value.map((image) => image.id));
        loaded.value = [
            ...loaded.value,
            ...answer.data.images.filter((image) => !known.has(image.id)),
        ];
        nextCursor.value = answer.data.nextCursor;
    }
}

function onKey(event: KeyboardEvent): void {
    if (
        props.expanded === null ||
        keyBelongsElsewhere(event, event.target as HTMLElement | null)
    ) {
        return;
    }

    const action = actionForKey(event.key, event.target as HTMLElement | null);

    if (action === null) {
        return;
    }

    event.preventDefault();

    if (action === 'close') {
        close();
    } else {
        open(
            action === 'next'
                ? props.expanded.nextId
                : props.expanded.previousId,
        );
    }
}

onMounted(() => {
    window.addEventListener('keydown', onKey);

    if (sentinel.value !== null && 'IntersectionObserver' in window) {
        observer = new IntersectionObserver(
            ([entry]) => {
                if (entry.isIntersecting) {
                    void loadMore();
                }
            },
            { rootMargin: '600px' },
        );
        observer.observe(sentinel.value);
    }
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    observer?.disconnect();
});

const title = computed(() => props.openGraph?.title ?? props.gallery.name);
</script>

<template>
    <Head :title="title">
        <template v-if="openGraph">
            <meta
                property="og:title"
                :content="openGraph.title"
                head-key="og:title"
            />
            <meta
                v-if="openGraph.description"
                property="og:description"
                :content="openGraph.description"
                head-key="og:description"
            />
            <meta
                v-if="openGraph.image"
                property="og:image"
                :content="openGraph.image"
                head-key="og:image"
            />
            <meta
                property="og:url"
                :content="openGraph.url"
                head-key="og:url"
            />
            <meta property="og:type" content="website" head-key="og:type" />
        </template>
    </Head>

    <div
        class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-6 text-text lg:p-8"
    >
        <header class="flex flex-col gap-2" :inert="modal || undefined">
            <h1 class="text-2xl font-semibold text-text">{{ gallery.name }}</h1>
            <p v-if="gallery.description" class="text-text-muted">
                {{ gallery.description }}
            </p>
            <Link
                v-if="gallery.eventUrl"
                :href="gallery.eventUrl"
                class="text-sm underline"
                >{{ gallery.eventName }}</Link
            >
        </header>

        <GalleryGrid
            :images="loaded"
            :expanded-id="expanded?.image.id ?? null"
            :inert-tiles="modal"
            @open="open"
        >
            <template #panel>
                <ExpandedImage
                    v-if="expanded"
                    :key="expanded.image.id"
                    :expanded="expanded"
                    @previous="open(expanded.previousId)"
                    @next="open(expanded.nextId)"
                    @close="close"
                    @modal="modal = $event"
                />
            </template>
        </GalleryGrid>

        <div ref="sentinel" aria-hidden="true" />
        <Button
            v-if="nextCursor !== null"
            variant="outline"
            class="self-center"
            :disabled="loading"
            :inert="modal || undefined"
            @click="loadMore"
            >{{ $t('Load more images') }}</Button
        >
        <p class="sr-only" role="status" aria-live="polite">
            {{ announcement }}
        </p>
    </div>
</template>

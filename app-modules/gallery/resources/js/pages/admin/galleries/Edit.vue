<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { index as galleriesIndex } from '@/routes/admin/galleries';
import { index as moderationIndex } from '@/routes/admin/moderation';
import GalleryForm from '../../../components/admin/GalleryForm.vue';
import ImageManager from '../../../components/admin/ImageManager.vue';

/**
 * One gallery, new or existing (ADR-0077): the master data first, then —
 * once the gallery exists — the images. A new gallery has no images to
 * manage yet, so the second section only appears after the first save.
 */
type Option = { id: string; name: string };

const props = defineProps<{
    gallery: Konventix.Gallery.Data.GalleryEditData | null;
    brand: Option;
    brands: Option[];
    events: Option[];
    galleries: Option[];
    commentModes: { value: string; label: string }[];
    canModerate: boolean;
    openReports: number;
}>();
</script>

<template>
    <Head :title="props.gallery?.name ?? $t('New gallery')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.gallery?.name ?? $t('New gallery')"
            :description="props.brand.name"
        >
            <Button
                v-if="props.canModerate && props.openReports > 0"
                variant="outline"
                as-child
            >
                <Link :href="moderationIndex({ query: { kind: 'reports' } })">
                    {{
                        $t(':count open reports', {
                            count: String(props.openReports),
                        })
                    }}
                </Link>
            </Button>
            <Button variant="outline" as-child>
                <Link :href="galleriesIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All galleries') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <GalleryForm
            :gallery="props.gallery"
            :brand="props.brand"
            :brands="props.brands"
            :events="props.events"
            :images="props.gallery?.images ?? []"
            :comment-modes="props.commentModes"
        />

        <ImageManager
            v-if="props.gallery !== null"
            :gallery-id="props.gallery.id"
            :images="props.gallery.images"
            :cover-image-id="props.gallery.coverImageId"
            :targets="props.galleries.filter((g) => g.id !== props.gallery?.id)"
        />
    </div>
</template>

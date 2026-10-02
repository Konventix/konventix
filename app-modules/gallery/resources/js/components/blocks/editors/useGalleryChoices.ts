import type { Ref } from 'vue';
import { onMounted, ref } from 'vue';
import { choices as galleryChoices } from '@/routes/admin/galleries';

export type GalleryChoice = {
    id: string;
    name: string;
    state: 'draft' | 'published';
    visibility: 'public' | 'members' | 'event';
};

/**
 * The page brand's galleries for the block editor: the composer's context
 * carries media and events only, so the editor asks Gallery's console
 * endpoint once when it mounts. No brand means nothing to pick.
 */
export function useGalleryChoices(brandId: () => string | null): {
    choices: Ref<GalleryChoice[]>;
    loading: Ref<boolean>;
    failed: Ref<boolean>;
} {
    const choices = ref<GalleryChoice[]>([]);
    const loading = ref(true);
    const failed = ref(false);

    onMounted(async () => {
        const brand = brandId();

        if (brand === null) {
            loading.value = false;

            return;
        }

        try {
            const response = await fetch(
                galleryChoices({ query: { brand } }).url,
                { headers: { Accept: 'application/json' } },
            );

            if (response.ok) {
                choices.value = (await response.json()) as GalleryChoice[];
            } else {
                failed.value = true;
            }
        } catch {
            failed.value = true;
        } finally {
            loading.value = false;
        }
    });

    return { choices, loading, failed };
}

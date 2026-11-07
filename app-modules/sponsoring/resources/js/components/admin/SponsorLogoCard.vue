<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
/**
 * The light logo and the optional dark one, with the preview on a light and
 * on a dark background. Both panels sit inside a `.dark` wrapper, so their
 * tokens are fixed whatever theme the console itself is in.
 */
const logoMediaId = defineModel<string | null>('logoMediaId', {
    required: true,
});
const logoDarkMediaId = defineModel<string | null>('logoDarkMediaId', {
    required: true,
});

const props = defineProps<{
    media: Konventix.Platform.Data.MediaItemData[];
    brandId: string;
    errors: Partial<Record<string, string>>;
}>();

const { canManageMedia } = useAdminCapabilities();

function urlOf(mediaId: string | null): string | null {
    return mediaId === null
        ? null
        : (props.media.find((item) => item.id === mediaId)?.url ?? null);
}

// MediaPicker's quick upload keeps the new file in its own list and only emits
// the id, so the page's `media` prop does not know it yet and the preview
// would stay blank. Reload just that prop to pick the new file up.
watch(
    () => [logoMediaId.value, logoDarkMediaId.value],
    (ids) => {
        const unknown = ids.some(
            (id) => id !== null && !props.media.some((item) => item.id === id),
        );

        if (unknown) {
            router.reload({ only: ['media'] });
        }
    },
);

const lightUrl = computed(() => urlOf(logoMediaId.value));
const darkUrl = computed(() => urlOf(logoDarkMediaId.value) ?? lightUrl.value);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Logo') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-4">
            <p id="sponsor-logo-hint" class="text-xs text-text-muted">
                {{
                    $t(
                        'A landscape picture from this brand’s media library. Without a dark logo the light one is used in both themes.',
                    )
                }}
            </p>
            <MediaPicker
                v-model="logoMediaId"
                :label="$t('Logo (light mode)')"
                :media="media"
                :brand-id="brandId"
                :can-upload="canManageMedia"
                described-by="sponsor-logo-hint"
            />
            <InputError :message="errors.logoMediaId" />
            <MediaPicker
                v-model="logoDarkMediaId"
                :label="$t('Logo (dark mode)')"
                :media="media"
                :brand-id="brandId"
                :can-upload="canManageMedia"
                described-by="sponsor-logo-hint"
            />
            <InputError :message="errors.logoDarkMediaId" />

            <div class="grid gap-2">
                <span class="text-sm font-medium text-text">
                    {{ $t('Preview') }}
                </span>
                <p v-if="lightUrl === null" class="text-xs text-text-muted">
                    {{ $t('Pick a logo to see it here.') }}
                </p>
                <div v-else class="grid gap-2">
                    <span class="text-xs text-text-muted">
                        {{ $t('On a light background') }}
                    </span>
                    <div class="dark">
                        <div
                            class="flex h-24 items-center justify-center rounded-md border border-border bg-surface-inverted p-4"
                        >
                            <img
                                :src="lightUrl"
                                alt=""
                                class="h-12 w-auto max-w-full object-contain"
                            />
                        </div>
                    </div>
                    <span class="text-xs text-text-muted">
                        {{ $t('On a dark background') }}
                    </span>
                    <div class="dark">
                        <div
                            class="flex h-24 items-center justify-center rounded-md border border-border bg-surface p-4"
                        >
                            <img
                                :src="darkUrl ?? lightUrl"
                                alt=""
                                class="h-12 w-auto max-w-full object-contain"
                            />
                        </div>
                    </div>
                </div>
            </div>
        </CardContent>
    </Card>
</template>

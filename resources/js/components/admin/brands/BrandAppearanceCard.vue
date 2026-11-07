<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';

/** Logo and favicon pickers; edits the page's own details form. */
const props = defineProps<{
    form: InertiaForm<{
        logoMediaId: string | null;
        logoDarkMediaId: string | null;
        faviconMediaId: string | null;
    }>;
    brandId: string;
    /** This brand's images, offered to the asset pickers (ADR-0035). */
    media: Konventix.Platform.Data.MediaItemData[];
}>();

const emit = defineEmits<{ submit: [] }>();

const form = props.form;

const { canManageMedia } = useAdminCapabilities();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Appearance') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-6" @submit.prevent="emit('submit')">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            "The mark in this brand's topbar and the icon in the browser tab. Anything left unset falls back to the bundled Konventix artwork. Files come from this brand's media library.",
                        )
                    }}
                </p>

                <MediaPicker
                    :brand-id="props.brandId"
                    :can-upload="canManageMedia"
                    v-model="form.logoMediaId"
                    :label="$t('Logo (light mode)')"
                    :media="media"
                />
                <InputError :message="form.errors.logoMediaId" />

                <MediaPicker
                    :brand-id="props.brandId"
                    :can-upload="canManageMedia"
                    v-model="form.logoDarkMediaId"
                    :label="$t('Logo (dark mode)')"
                    :media="media"
                    described-by="logo-dark-hint"
                />
                <p id="logo-dark-hint" class="-mt-4 text-xs text-text-muted">
                    {{
                        $t(
                            'Optional. Without one, the light mark is used in both themes.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.logoDarkMediaId" />

                <MediaPicker
                    :brand-id="props.brandId"
                    :can-upload="canManageMedia"
                    v-model="form.faviconMediaId"
                    :label="$t('Favicon')"
                    :media="media"
                    described-by="favicon-hint"
                />
                <p id="favicon-hint" class="-mt-4 text-xs text-text-muted">
                    {{ $t('A square PNG or SVG.') }}
                </p>
                <InputError :message="form.errors.faviconMediaId" />

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save appearance') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </CardContent>
    </Card>
</template>

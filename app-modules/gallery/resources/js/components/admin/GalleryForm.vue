<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    create as createGallery,
    destroy as destroyGallery,
    publish as publishGallery,
    store as storeGallery,
    unpublish as unpublishGallery,
    update as updateGallery,
} from '@/routes/admin/galleries';

/**
 * A gallery's master data (D-GAL-01): name, address, description, event,
 * who may see it, how comments work and the cover; plus publishing and
 * deletion, which act on the saved gallery, not on the form.
 *
 * The address follows the name until the organiser edits it. The cover is
 * chosen among the gallery's processed images, so a new gallery has none.
 */
type Option = { id: string; name: string };
type Visibility = Konventix.Gallery.Enums.GalleryVisibility;

const props = defineProps<{
    gallery: Konventix.Gallery.Data.GalleryEditData | null;
    brand: Option;
    brands: Option[];
    events: Option[];
    images: Konventix.Gallery.Data.GalleryImageRowData[];
    commentModes: { value: string; label: string }[];
}>();

const form = useForm({
    brand_id: props.brand.id,
    name: props.gallery?.name ?? '',
    slug: props.gallery?.slug ?? '',
    description: props.gallery?.description ?? '',
    eventId: (props.gallery?.eventId ?? null) as string | null,
    visibility: (props.gallery?.visibility ?? 'public') as Visibility,
    commentMode: (props.gallery?.commentMode ?? 'open') as string,
    coverImageId: (props.gallery?.coverImageId ?? null) as string | null,
});

useUnsavedChanges(() => form.isDirty);

const slugTouched = ref(props.gallery !== null);

/** Lowercase ASCII words joined by hyphens, the address format the server accepts. */
function slugify(value: string): string {
    return value
        .toLowerCase()
        .replace(/ä/g, 'ae')
        .replace(/ö/g, 'oe')
        .replace(/ü/g, 'ue')
        .replace(/ß/g, 'ss')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 140)
        .replace(/-+$/g, '');
}

function onName(): void {
    if (!slugTouched.value) {
        form.slug = slugify(form.name);
    }
}

const visibilities = computed<
    { value: Visibility; label: string; hint: string }[]
>(() => [
    {
        value: 'public',
        label: trans('Everyone'),
        hint: trans('Anyone with the link, signed in or not.'),
    },
    {
        value: 'members',
        label: trans('Members'),
        hint: trans('Only signed-in members of the brand.'),
    },
    {
        value: 'event',
        label: trans('Event participants'),
        hint: trans('Only people admitted to the event you choose below.'),
    },
]);

const readyImages = computed(() =>
    props.images.filter((image) => image.processingState === 'ready'),
);

function switchBrand(event: Event): void {
    router.get(
        createGallery({
            query: { brand: (event.target as HTMLSelectElement).value },
        }).url,
    );
}

function submit(): void {
    const submission = form.transform((data) => ({
        ...data,
        description: data.description.trim() === '' ? null : data.description,
        eventId: data.eventId === '' ? null : data.eventId,
    }));

    if (props.gallery === null) {
        submission.post(storeGallery().url, { preserveScroll: true });

        return;
    }

    submission.put(updateGallery(props.gallery.id).url, {
        preserveScroll: true,
    });
}

const publishError = ref<string | null>(null);
const published = computed(() => props.gallery?.state === 'published');

function togglePublished(): void {
    if (props.gallery === null) {
        return;
    }

    publishError.value = null;

    const options = {
        preserveScroll: true,
        onError: (errors: Record<string, string>) => {
            publishError.value = errors.publish ?? null;
        },
    };

    if (published.value) {
        router.delete(unpublishGallery(props.gallery.id).url, options);
    } else {
        router.post(publishGallery(props.gallery.id).url, {}, options);
    }
}

const ask = useConfirm();

async function destroy(): Promise<void> {
    if (
        props.gallery === null ||
        !(await ask({
            title: trans(
                'Delete this gallery with all its images? This cannot be undone.',
            ),
            confirmLabel: trans('Delete'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroyGallery(props.gallery.id).url);
}
</script>

<template>
    <div class="grid gap-6 lg:grid-cols-3">
        <form
            class="flex flex-col gap-6 lg:col-span-2"
            novalidate
            @submit.prevent="submit"
        >
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Details') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4">
                    <div
                        v-if="props.gallery === null && props.brands.length > 1"
                        class="grid gap-2"
                    >
                        <Label for="gallery-brand">{{ $t('Brand') }}</Label>
                        <select
                            id="gallery-brand"
                            class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                            :value="props.brand.id"
                            @change="switchBrand"
                        >
                            <option
                                v-for="option in props.brands"
                                :key="option.id"
                                :value="option.id"
                            >
                                {{ option.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.brand_id" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="gallery-name">{{ $t('Name') }}</Label>
                        <Input
                            id="gallery-name"
                            v-model="form.name"
                            maxlength="120"
                            @input="onName"
                        />
                        <InputError :message="form.errors.name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="gallery-slug">{{ $t('Address') }}</Label>
                        <Input
                            id="gallery-slug"
                            v-model="form.slug"
                            maxlength="140"
                            aria-describedby="gallery-slug-hint"
                            @input="slugTouched = true"
                        />
                        <p
                            id="gallery-slug-hint"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'Lowercase letters, digits and hyphens; part of the gallery’s link.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.slug" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="gallery-description">
                            {{ $t('Description') }}
                        </Label>
                        <Textarea
                            id="gallery-description"
                            v-model="form.description"
                            rows="3"
                            maxlength="500"
                            aria-describedby="gallery-description-count"
                        />
                        <p
                            id="gallery-description-count"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(':count of 500 characters', {
                                    count: String(form.description.length),
                                })
                            }}
                        </p>
                        <InputError :message="form.errors.description" />
                    </div>

                    <fieldset class="grid gap-2">
                        <legend class="text-sm font-medium text-text">
                            {{ $t('Visible to') }}
                        </legend>
                        <label
                            v-for="option in visibilities"
                            :key="option.value"
                            class="flex items-start gap-2 text-sm"
                        >
                            <input
                                v-model="form.visibility"
                                type="radio"
                                name="visibility"
                                class="mt-1 size-4"
                                :value="option.value"
                            />
                            <span>
                                <span class="block text-text">
                                    {{ option.label }}
                                </span>
                                <span class="block text-xs text-text-muted">
                                    {{ option.hint }}
                                </span>
                            </span>
                        </label>
                        <InputError :message="form.errors.visibility" />
                    </fieldset>

                    <div class="grid gap-2">
                        <Label for="gallery-event">{{ $t('Event') }}</Label>
                        <select
                            id="gallery-event"
                            v-model="form.eventId"
                            class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                            aria-describedby="gallery-event-hint"
                            :aria-required="form.visibility === 'event'"
                        >
                            <option :value="null">{{ $t('No event') }}</option>
                            <option
                                v-for="event in props.events"
                                :key="event.id"
                                :value="event.id"
                            >
                                {{ event.name }}
                            </option>
                        </select>
                        <p
                            id="gallery-event-hint"
                            class="text-xs text-text-muted"
                        >
                            {{
                                form.visibility === 'event'
                                    ? $t(
                                          'Required: its participants may see this gallery.',
                                      )
                                    : $t(
                                          'Optional: shows the gallery on the event’s page.',
                                      )
                            }}
                        </p>
                        <InputError :message="form.errors.eventId" />
                    </div>

                    <fieldset class="grid gap-2">
                        <legend class="text-sm font-medium text-text">
                            {{ $t('Comments') }}
                        </legend>
                        <label
                            v-for="mode in props.commentModes"
                            :key="mode.value"
                            class="flex items-center gap-2 text-sm"
                        >
                            <input
                                v-model="form.commentMode"
                                type="radio"
                                name="commentMode"
                                class="size-4"
                                :value="mode.value"
                            />
                            {{ mode.label }}
                        </label>
                        <InputError :message="form.errors.commentMode" />
                    </fieldset>

                    <div v-if="props.gallery !== null" class="grid gap-2">
                        <Label for="gallery-cover">{{ $t('Cover') }}</Label>
                        <div class="flex items-center gap-3">
                            <select
                                id="gallery-cover"
                                v-model="form.coverImageId"
                                class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                            >
                                <option :value="null">
                                    {{ $t('First image') }}
                                </option>
                                <option
                                    v-for="(image, index) in readyImages"
                                    :key="image.id"
                                    :value="image.id"
                                >
                                    {{
                                        image.caption ||
                                        image.originalFilename ||
                                        $t('Image :number', {
                                            number: String(index + 1),
                                        })
                                    }}
                                </option>
                            </select>
                            <img
                                v-if="
                                    readyImages.find(
                                        (image) =>
                                            image.id === form.coverImageId,
                                    )?.thumbUrl
                                "
                                :src="
                                    readyImages.find(
                                        (image) =>
                                            image.id === form.coverImageId,
                                    )?.thumbUrl ?? ''
                                "
                                alt=""
                                class="size-12 rounded-md object-cover"
                            />
                        </div>
                        <InputError :message="form.errors.coverImageId" />
                    </div>
                </CardContent>
            </Card>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save') }}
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

        <div v-if="props.gallery !== null" class="flex flex-col gap-6">
            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Publishing') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-3">
                    <p class="text-sm text-text-muted">
                        {{
                            published
                                ? $t('This gallery is published.')
                                : $t(
                                      'This gallery is a draft. Publishing needs at least one processed image.',
                                  )
                        }}
                    </p>
                    <p v-if="props.gallery.moving" class="text-sm text-warning">
                        {{
                            $t(
                                'The images’ files are still being moved after a visibility change.',
                            )
                        }}
                    </p>
                    <Button
                        type="button"
                        :variant="published ? 'outline' : 'default'"
                        :aria-describedby="
                            publishError ? 'gallery-publish-error' : undefined
                        "
                        @click="togglePublished"
                    >
                        {{ published ? $t('Unpublish') : $t('Publish') }}
                    </Button>
                    <InputError
                        id="gallery-publish-error"
                        :message="publishError ?? undefined"
                    />
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Delete') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-3">
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Deleting a gallery removes all its images, comments and reports.',
                            )
                        }}
                    </p>
                    <Button
                        type="button"
                        variant="destructive"
                        @click="destroy"
                    >
                        <Trash2 class="size-4" />
                        {{ $t('Delete') }}
                    </Button>
                </CardContent>
            </Card>
        </div>
    </div>
</template>

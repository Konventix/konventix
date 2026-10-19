<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Trash2 } from '@lucide/vue';
import { trans, transChoice } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    create as createSponsor,
    destroy as destroySponsor,
    index as sponsorsIndex,
    store as storeSponsor,
    update as updateSponsor,
} from '@/routes/admin/sponsors';

/**
 * One sponsor, new or existing (event sponsors design §4, D-SPO-01/02):
 * name, link, a light logo and an optional dark one from the brand's media
 * library, a Markdown description, and the active switch.
 *
 * The preview shows the picked logos on a light and on a dark background.
 * Both panels sit inside a `.dark` wrapper, so their tokens are fixed
 * whatever theme the console itself is in: `bg-surface-inverted` is the
 * light panel there, `bg-surface` the dark one. The server decides whether
 * a logo is landscape; the preview only shows it.
 *
 * The description preview is the *saved* text rendered server-side
 * (`descriptionHtml`) — no Markdown library in the browser.
 */
type Props = {
    sponsor: Konventix.Sponsoring.Data.SponsorEditData | null;
    brand: { id: string; name: string };
    brands: { id: string; name: string }[];
    media: Konventix.Platform.Data.MediaItemData[];
};

const props = defineProps<Props>();
const { canManageMedia } = useAdminCapabilities();

const form = useForm({
    brand_id: props.brand.id,
    name: props.sponsor?.name ?? '',
    url: props.sponsor?.url ?? '',
    logoMediaId: (props.sponsor?.logoMediaId ?? null) as string | null,
    logoDarkMediaId: (props.sponsor?.logoDarkMediaId ?? null) as string | null,
    description: props.sponsor?.description ?? '',
    active: props.sponsor?.active ?? true,
});

useUnsavedChanges(() => form.isDirty);

function urlOf(mediaId: string | null): string | null {
    return mediaId === null
        ? null
        : (props.media.find((item) => item.id === mediaId)?.url ?? null);
}

// MediaPicker's quick upload keeps the new file in its own list and only emits
// the id, so the page's `media` prop does not know it yet and the preview
// would stay blank. Reload just that prop to pick the new file up.
watch(
    () => [form.logoMediaId, form.logoDarkMediaId],
    (ids) => {
        const unknown = ids.some(
            (id) => id !== null && !props.media.some((item) => item.id === id),
        );

        if (unknown) {
            router.reload({ only: ['media'] });
        }
    },
);

const lightUrl = computed(() => urlOf(form.logoMediaId));
const darkUrl = computed(() => urlOf(form.logoDarkMediaId) ?? lightUrl.value);

function switchBrand(event: Event): void {
    const brand = (event.target as HTMLSelectElement).value;

    router.get(createSponsor({ query: { brand } }).url);
}

function submit(): void {
    const submission = form.transform((data) => ({
        ...data,
        description: data.description.trim() === '' ? null : data.description,
    }));

    if (props.sponsor === null) {
        submission.post(storeSponsor().url, { preserveScroll: true });

        return;
    }

    submission.put(updateSponsor(props.sponsor.id).url, {
        preserveScroll: true,
    });
}

const deleteError = ref<string | null>(null);

const ask = useConfirm();

async function destroy(): Promise<void> {
    if (
        props.sponsor === null ||
        !(await ask({
            title: trans('Delete this sponsor? This cannot be undone.'),
            confirmLabel: trans('Delete'),
            destructive: true,
        }))
    ) {
        return;
    }

    deleteError.value = null;

    router.delete(destroySponsor(props.sponsor.id).url, {
        preserveScroll: true,
        onError: (errors) => {
            deleteError.value = errors.sponsor ?? null;
        },
    });
}
</script>

<template>
    <Head :title="props.sponsor?.name ?? $t('New sponsor')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.sponsor?.name ?? $t('New sponsor')"
            :description="props.brand.name"
        >
            <Button variant="outline" as-child>
                <Link :href="sponsorsIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All sponsors') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form
            class="grid grid-cols-1 gap-6 lg:grid-cols-3"
            @submit.prevent="submit"
        >
            <div class="flex flex-col gap-6 lg:col-span-2">
                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Details') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="grid gap-4">
                        <div
                            v-if="
                                props.sponsor === null &&
                                props.brands.length > 1
                            "
                            class="grid gap-2"
                        >
                            <Label for="sponsor-brand">{{ $t('Brand') }}</Label>
                            <NativeSelect
                                id="sponsor-brand"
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
                            </NativeSelect>
                            <InputError :message="form.errors.brand_id" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="sponsor-name">{{ $t('Name') }}</Label>
                            <Input
                                id="sponsor-name"
                                v-model="form.name"
                                maxlength="120"
                            />
                            <InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="sponsor-url">{{ $t('Website') }}</Label>
                            <Input
                                id="sponsor-url"
                                v-model="form.url"
                                type="url"
                                inputmode="url"
                                :placeholder="'https://'"
                            />
                            <InputError :message="form.errors.url" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="sponsor-description">
                                {{ $t('Description (Markdown)') }}
                            </Label>
                            <Textarea
                                id="sponsor-description"
                                v-model="form.description"
                                rows="5"
                                aria-describedby="sponsor-description-hint"
                            />
                            <p
                                id="sponsor-description-hint"
                                class="text-xs text-text-muted"
                            >
                                {{
                                    $t(
                                        'Shown by the Sponsor Hero block when the block brings no text of its own.',
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.description" />
                        </div>
                        <div
                            v-if="props.sponsor?.descriptionHtml"
                            class="grid gap-2"
                        >
                            <span class="text-sm font-medium text-text">
                                {{ $t('Preview of the saved description') }}
                            </span>
                            <!-- Rendered server-side by SponsorMarkdown, which strips raw HTML. -->
                            <!-- eslint-disable-next-line vue/no-v-html -->
                            <div
                                class="sponsor-prose rounded-md bg-surface-muted p-3 text-sm text-text"
                                v-html="props.sponsor.descriptionHtml"
                            />
                        </div>
                        <label class="flex items-center gap-2 text-sm">
                            <input
                                v-model="form.active"
                                type="checkbox"
                                class="size-4 rounded border-border"
                                aria-describedby="sponsor-active-hint"
                            />
                            {{ $t('Active — shown on events and in blocks') }}
                        </label>
                        <p
                            id="sponsor-active-hint"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'An inactive sponsor stays visible on events that have already ended.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.active" />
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
            </div>

            <div class="flex flex-col gap-6">
                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Logo') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="grid gap-4">
                        <p
                            id="sponsor-logo-hint"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'A landscape picture from this brand’s media library. Without a dark logo the light one is used in both themes.',
                                )
                            }}
                        </p>
                        <MediaPicker
                            v-model="form.logoMediaId"
                            :label="$t('Logo (light mode)')"
                            :media="props.media"
                            :brand-id="props.brand.id"
                            :can-upload="canManageMedia"
                            described-by="sponsor-logo-hint"
                        />
                        <InputError :message="form.errors.logoMediaId" />
                        <MediaPicker
                            v-model="form.logoDarkMediaId"
                            :label="$t('Logo (dark mode)')"
                            :media="props.media"
                            :brand-id="props.brand.id"
                            :can-upload="canManageMedia"
                            described-by="sponsor-logo-hint"
                        />
                        <InputError :message="form.errors.logoDarkMediaId" />

                        <div class="grid gap-2">
                            <span class="text-sm font-medium text-text">
                                {{ $t('Preview') }}
                            </span>
                            <p
                                v-if="lightUrl === null"
                                class="text-xs text-text-muted"
                            >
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

                <Card v-if="props.sponsor !== null">
                    <CardHeader>
                        <CardTitle>{{ $t('Delete') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="grid gap-3">
                        <p class="text-sm text-text-muted">
                            {{
                                transChoice(
                                    '{1} Chosen for :count event|[0,*] Chosen for :count events',
                                    props.sponsor.eventCount,
                                )
                            }}
                        </p>
                        <p class="text-sm text-text-muted">
                            {{
                                transChoice(
                                    '{1} Chosen for :count competition|[0,*] Chosen for :count competitions',
                                    props.sponsor.competitionCount,
                                )
                            }}
                        </p>
                        <p
                            v-for="usage in props.sponsor.usages"
                            :key="usage.label"
                            class="text-sm text-text-muted"
                        >
                            {{ transChoice(usage.label, usage.count) }}
                        </p>
                        <p class="text-sm text-text-muted">
                            {{
                                transChoice(
                                    '{1} Used on :count page|[0,*] Used on :count pages',
                                    props.sponsor.pageCount,
                                )
                            }}
                        </p>
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'A sponsor that an event, a competition, a prize or a page block still uses cannot be deleted — deactivate it instead.',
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
                        <InputError :message="deleteError ?? undefined" />
                    </CardContent>
                </Card>
            </div>
        </form>
    </div>
</template>

<style scoped>
.sponsor-prose :deep(p + p) {
    margin-top: 0.5rem;
}

.sponsor-prose :deep(a) {
    text-decoration: underline;
}
</style>

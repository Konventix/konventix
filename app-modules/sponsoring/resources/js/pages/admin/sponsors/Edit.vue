<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    create as createSponsor,
    index as sponsorsIndex,
    store as storeSponsor,
    update as updateSponsor,
} from '@/routes/admin/sponsors';
import SponsorDeleteCard from '../../../components/admin/SponsorDeleteCard.vue';
import SponsorLogoCard from '../../../components/admin/SponsorLogoCard.vue';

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
const props = defineProps<{
    sponsor: Konventix.Sponsoring.Data.SponsorEditData | null;
    brand: { id: string; name: string };
    brands: { id: string; name: string }[];
    media: Konventix.Platform.Data.MediaItemData[];
}>();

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
                <SponsorLogoCard
                    v-model:logo-media-id="form.logoMediaId"
                    v-model:logo-dark-media-id="form.logoDarkMediaId"
                    :media="props.media"
                    :brand-id="props.brand.id"
                    :errors="form.errors"
                />

                <SponsorDeleteCard
                    v-if="props.sponsor !== null"
                    :sponsor="props.sponsor"
                />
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

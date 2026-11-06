<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
/**
 * The name, public address, banner and ticket image of the event, as the
 * first rows of the Details card. A fragment on purpose: the card's
 * `flex gap-4` column spaces these rows exactly as when they sat in the page.
 */
const name = defineModel<string>('name', { required: true });
const slug = defineModel<string>('slug', { required: true });
const legacySlug = defineModel<Konventix.Event.Data.EventData['legacySlug']>(
    'legacySlug',
    { required: true },
);
const description = defineModel<Konventix.Event.Data.EventData['description']>(
    'description',
    { required: true },
);
const bannerMediaId = defineModel<
    Konventix.Event.Data.EventData['bannerMediaId']
>('bannerMediaId', { required: true });
const ticketImageMediaId = defineModel<
    Konventix.Event.Data.EventData['ticketImageMediaId']
>('ticketImageMediaId', { required: true });

defineProps<{
    errors: Partial<Record<string, string>>;
    /** The brand's images for the banner picker (#292). */
    media: Konventix.Platform.Data.MediaItemData[];
    brandId: string;
}>();

const { canManageMedia } = useAdminCapabilities();

/**
 * In the script, not the template: the sample path's angle brackets would
 * read as a tag to the template parser.
 */
function legacySlugHint(): string {
    return trans(
        "Optional. The slug a previous system published this event under: /events/<legacy slug> redirects permanently to this event's page. It must not match any event's slug or another event's legacy slug.",
    );
}
</script>

<template>
    <div class="grid grid-cols-2 gap-4">
        <div class="grid gap-2">
            <Label for="edit-name">{{ $t('Name') }}</Label>
            <Input id="edit-name" v-model="name" />
            <InputError :message="errors.name" />
        </div>
        <div class="grid gap-2">
            <Label for="edit-slug">{{ $t('Slug') }}</Label>
            <Input id="edit-slug" v-model="slug" />
            <InputError :message="errors.slug" />
        </div>
    </div>
    <div class="grid gap-2">
        <Label for="edit-legacy-slug">
            {{ $t('Legacy slug (redirect)') }}
        </Label>
        <Input
            id="edit-legacy-slug"
            v-model="legacySlug"
            aria-describedby="edit-legacy-slug-hint"
        />
        <p id="edit-legacy-slug-hint" class="text-xs text-text-muted">
            {{ legacySlugHint() }}
        </p>
        <InputError :message="errors.legacySlug" />
    </div>
    <div class="grid gap-2">
        <Label for="edit-description">{{ $t('Description') }}</Label>
        <Input id="edit-description" v-model="description" />
        <InputError :message="errors.description" />
    </div>
    <div class="grid gap-2">
        <!-- The banner (#292): on the ticket page, the ticket
                             PDF, the public event page and every mail. -->
        <MediaPicker
            v-model="bannerMediaId"
            :label="$t('Banner')"
            :media="media"
            :brand-id="brandId"
            :can-upload="canManageMedia"
        />
        <p class="text-xs text-text-muted">
            {{
                $t(
                    'A wide picture — it heads the ticket, the public event page and every mail about this event.',
                )
            }}
        </p>
        <InputError :message="errors.bannerMediaId" />
    </div>
    <div class="grid gap-2">
        <MediaPicker
            v-model="ticketImageMediaId"
            :label="$t('Ticket image')"
            :media="media"
            :brand-id="brandId"
            :can-upload="canManageMedia"
        />
        <p class="text-xs text-text-muted">
            {{
                $t(
                    'Shown on tickets and in the ticket PDF instead of the banner. Leave empty to use the banner.',
                )
            }}
        </p>
        <InputError :message="errors.ticketImageMediaId" />
    </div>
</template>

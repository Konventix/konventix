<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, ExternalLink } from '@lucide/vue';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    index as contentIndex,
    update as updateEntry,
} from '@/routes/admin/content';
import { index as moderationIndex } from '@/routes/admin/moderation';
import ContentEntryFormCard from '../../../components/admin/ContentEntryFormCard.vue';
import ContentMailCard from '../../../components/admin/ContentMailCard.vue';
import ContentPublicationCard from '../../../components/admin/ContentPublicationCard.vue';
import { contentTypeLabel, publicationStateLabel } from '../../../lib/labels';

/**
 * One entry: its content on the left, its lifecycle on the right.
 *
 * The split is the domain's, not a layout preference — saving edits content
 * and never republishes (`UpdateEntry` leaves `state` and `published_at`
 * alone), while every button in the lifecycle card is one Action with its own
 * events. `transitions` comes from the server, so the console cannot offer a
 * move the Actions would refuse.
 */
const props = defineProps<{
    // The editable half is the backend's own `ContentEntryData` (ADR-0009 —
    // no hand-written payload types), plus the read-only context the editor
    // shows around it.
    entry: Konventix.Content.Data.ContentEntryData & {
        id: string;
        state: Konventix.Content.Enums.PublicationState;
        publishedAt: string | null;
        brandName: string;
        /** Absent while the entry is not live — a draft has no reader-facing page. */
        publicUrl: string | null;
    };
    types: Konventix.Content.Enums.ContentType[];
    audiences: Konventix.Content.Enums.Audience[];
    urgencies: Konventix.Content.Enums.Urgency[];
    notificationAudiences: Konventix.Content.Enums.NotificationAudience[];
    transitions: string[];
    comments: { pending: number; total: number };
    /** The announcement's mail wave (#354); null for news and pages. */
    mailWave: Konventix.Messaging.Data.MailWaveSummaryData | null;
    /** The delivery log filtered to this wave, for a reader who may open it. */
    mailLogUrl: string | null;
    /** The test send's prefill: the operator's own address. */
    testMailAddresses: string[];
}>();

const form = useForm({
    type: props.entry.type,
    title: props.entry.title,
    slug: props.entry.slug,
    audience: props.entry.audience,
    commentsEnabled: props.entry.commentsEnabled,
    teaser: props.entry.teaser,
    body: props.entry.body,
    urgency: props.entry.urgency,
    mailFullText: props.entry.mailFullText,
    // Whom the notification reaches (#25, #102); stored for announcements
    // only — `UpdateEntry` keeps `members` for every other type.
    notificationAudience: props.entry.notificationAudience,
    // Empty string in the field, null on the wire — the column is nullable
    // and an empty ULID is not a value the Data object would accept.
    eventId: props.entry.eventId ?? '',
});

useUnsavedChanges(() => form.isDirty);

const isAnnouncement = computed(() => form.type === 'announcement');

const stateClasses: Record<Konventix.Content.Enums.PublicationState, string> = {
    draft: 'bg-subtle text-text-muted',
    scheduled: 'bg-accent/15 text-accent',
    published: 'bg-success/15 text-success',
    unpublished: 'bg-warning/15 text-warning',
    archived: 'bg-subtle text-text-muted',
};

function submit(): void {
    form.transform((data) => ({
        ...data,
        eventId: data.eventId === '' ? null : data.eventId,
    })).put(updateEntry(props.entry.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t(':title — Content', { title: props.entry.title })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.entry.title"
            :description="`${contentTypeLabel(props.entry.type)} · ${props.entry.brandName}`"
        >
            <span
                class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                :class="
                    stateClasses[props.entry.state] ??
                    'bg-subtle text-text-muted'
                "
            >
                {{ publicationStateLabel(props.entry.state) }}
            </span>
            <Button v-if="props.entry.publicUrl" variant="outline" as-child>
                <a :href="props.entry.publicUrl" target="_blank" rel="noopener">
                    <ExternalLink class="size-4" />
                    {{ $t('View public page') }}
                </a>
            </Button>
            <Button variant="outline" as-child>
                <Link :href="contentIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All content') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <ContentEntryFormCard
                v-model:type="form.type"
                v-model:title="form.title"
                v-model:slug="form.slug"
                v-model:audience="form.audience"
                v-model:comments-enabled="form.commentsEnabled"
                v-model:teaser="form.teaser"
                v-model:body="form.body"
                v-model:urgency="form.urgency"
                v-model:mail-full-text="form.mailFullText"
                v-model:notification-audience="form.notificationAudience"
                v-model:event-id="form.eventId"
                :types="props.types"
                :audiences="props.audiences"
                :urgencies="props.urgencies"
                :notification-audiences="props.notificationAudiences"
                :is-announcement="isAnnouncement"
                :is-dirty="form.isDirty"
                :processing="form.processing"
                :errors="form.errors"
                @submit="submit"
            />

            <div class="flex flex-col gap-6">
                <ContentPublicationCard
                    :entry-id="props.entry.id"
                    :published-at="props.entry.publishedAt"
                    :transitions="props.transitions"
                    :is-announcement="isAnnouncement"
                />

                <ContentMailCard
                    v-if="props.mailWave !== null"
                    :entry-id="props.entry.id"
                    :mail-wave="props.mailWave"
                    :mail-log-url="props.mailLogUrl"
                    :test-mail-addresses="props.testMailAddresses"
                    :entry-dirty="form.isDirty"
                />

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Comments') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-3">
                        <p class="text-sm text-text-muted">
                            {{
                                $t(
                                    ':total total, :pending awaiting moderation.',
                                    {
                                        total: String(props.comments.total),
                                        pending: String(props.comments.pending),
                                    },
                                )
                            }}
                        </p>
                        <Button variant="outline" as-child>
                            <Link
                                :href="
                                    moderationIndex({
                                        query: { kind: 'pending' },
                                    }).url
                                "
                            >
                                {{ $t('Moderation queue') }}
                            </Link>
                        </Button>
                    </CardContent>
                </Card>
            </div>
        </div>
    </div>
</template>

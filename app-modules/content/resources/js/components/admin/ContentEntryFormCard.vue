<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    audienceLabel,
    contentTypeLabel,
    notificationAudienceLabel,
    urgencyLabel,
} from '../../lib/labels';
/**
 * The editable half of an entry: one model per field, so the page keeps its
 * own `useForm` and its submit. Saving edits content and never republishes.
 * `eventId` is the empty string in the field, null on the wire (the page's
 * submit transforms it).
 */
const type = defineModel<Konventix.Content.Data.ContentEntryData['type']>(
    'type',
    { required: true },
);
const title = defineModel<Konventix.Content.Data.ContentEntryData['title']>(
    'title',
    { required: true },
);
const slug = defineModel<Konventix.Content.Data.ContentEntryData['slug']>(
    'slug',
    { required: true },
);
const audience = defineModel<
    Konventix.Content.Data.ContentEntryData['audience']
>('audience', { required: true });
const commentsEnabled = defineModel<
    Konventix.Content.Data.ContentEntryData['commentsEnabled']
>('commentsEnabled', { required: true });
const teaser = defineModel<Konventix.Content.Data.ContentEntryData['teaser']>(
    'teaser',
    { required: true },
);
const body = defineModel<Konventix.Content.Data.ContentEntryData['body']>(
    'body',
    { required: true },
);
const urgency = defineModel<Konventix.Content.Data.ContentEntryData['urgency']>(
    'urgency',
    { required: true },
);
const mailFullText = defineModel<
    Konventix.Content.Data.ContentEntryData['mailFullText']
>('mailFullText', { required: true });
const notificationAudience = defineModel<
    Konventix.Content.Data.ContentEntryData['notificationAudience']
>('notificationAudience', { required: true });
const eventId = defineModel<string>('eventId', { required: true });

defineProps<{
    types: Konventix.Content.Enums.ContentType[];
    audiences: Konventix.Content.Enums.Audience[];
    urgencies: Konventix.Content.Enums.Urgency[];
    notificationAudiences: Konventix.Content.Enums.NotificationAudience[];
    isAnnouncement: boolean;
    isDirty: boolean;
    processing: boolean;
    errors: Partial<Record<string, string>>;
}>();

const emit = defineEmits<{ submit: [] }>();
</script>

<template>
    <Card class="lg:col-span-2">
        <CardHeader>
            <CardTitle>{{ $t('Content') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="emit('submit')">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="entry-type">{{ $t('Type') }}</Label>
                        <NativeSelect id="entry-type" v-model="type">
                            <option
                                v-for="type in types"
                                :key="type"
                                :value="type"
                            >
                                {{ contentTypeLabel(type) }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.type" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="entry-audience">{{
                            $t('Visibility')
                        }}</Label>
                        <NativeSelect id="entry-audience" v-model="audience">
                            <option
                                v-for="audience in audiences"
                                :key="audience"
                                :value="audience"
                            >
                                {{ audienceLabel(audience) }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.audience" />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label for="entry-title">{{ $t('Title') }}</Label>
                    <Input id="entry-title" v-model="title" />
                    <InputError :message="errors.title" />
                </div>

                <div class="grid gap-2">
                    <Label for="entry-slug">{{ $t('Slug') }}</Label>
                    <Input id="entry-slug" v-model="slug" />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Public URL path. Changing it on a live entry breaks existing links.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.slug" />
                </div>

                <div class="grid gap-2">
                    <Label for="entry-teaser">{{ $t('Teaser') }}</Label>
                    <textarea
                        id="entry-teaser"
                        v-model="teaser"
                        rows="2"
                        class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                    />
                    <InputError :message="errors.teaser" />
                </div>

                <div class="grid gap-2">
                    <Label for="entry-body">{{ $t('Body') }}</Label>
                    <textarea
                        id="entry-body"
                        v-model="body"
                        rows="16"
                        class="rounded-md border border-border bg-surface px-3 py-2 font-mono text-sm"
                    />
                    <InputError :message="errors.body" />
                </div>

                <div v-if="isAnnouncement" class="grid gap-2">
                    <Label for="entry-urgency">{{ $t('Urgency') }}</Label>
                    <NativeSelect id="entry-urgency" v-model="urgency">
                        <option
                            v-for="urgency in urgencies"
                            :key="urgency"
                            :value="urgency"
                        >
                            {{ urgencyLabel(urgency) }}
                        </option>
                    </NativeSelect>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Intent only — Messaging decides which channels an urgent announcement reaches and when.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.urgency" />
                </div>

                <div v-if="isAnnouncement" class="grid gap-2">
                    <div class="flex items-center gap-2">
                        <Checkbox
                            id="entry-mail-full-text"
                            :model-value="mailFullText"
                            @update:model-value="
                                (value: boolean | 'indeterminate') => {
                                    mailFullText = value === true;
                                }
                            "
                        />
                        <Label for="entry-mail-full-text">{{
                            $t('Send the full text by mail')
                        }}</Label>
                    </div>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Off: the mail carries the title and a link to the article. On: the whole text travels in the mail; the link stays.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.mailFullText" />
                </div>

                <div v-if="isAnnouncement" class="grid gap-2">
                    <Label for="entry-notification-audience">{{
                        $t('Notify')
                    }}</Label>
                    <NativeSelect
                        id="entry-notification-audience"
                        v-model="notificationAudience"
                    >
                        <option
                            v-for="notificationAudience in notificationAudiences"
                            :key="notificationAudience"
                            :value="notificationAudience"
                        >
                            {{
                                notificationAudienceLabel(notificationAudience)
                            }}
                        </option>
                    </NativeSelect>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Separate from who may read the page. Registered and ticket holders need the event ID below.',
                            )
                        }}
                        {{
                            $t(
                                'Ticket holders are accounts a ticket is assigned to; buyers of unclaimed tickets are under Registered.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.notificationAudience" />
                </div>

                <div class="grid gap-2">
                    <Label for="entry-event">{{ $t('Event ID') }}</Label>
                    <Input
                        id="entry-event"
                        v-model="eventId"
                        :placeholder="
                            $t('Optional — scopes the entry to one event')
                        "
                    />
                    <InputError :message="errors.eventId" />
                </div>

                <div class="flex items-center gap-2">
                    <Checkbox
                        id="entry-comments"
                        :model-value="commentsEnabled"
                        @update:model-value="
                            (value: boolean | 'indeterminate') => {
                                commentsEnabled = value === true;
                            }
                        "
                    />
                    <Label for="entry-comments">{{
                        $t('Allow comments')
                    }}</Label>
                </div>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="processing">
                        {{ $t('Save') }}
                    </Button>
                    <span
                        v-if="isDirty"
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

<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { formatDateTime, withZoneName } from '@/lib/datetime';
import {
    archive as archiveEntry,
    publish as publishEntry,
    unpublish as unpublishEntry,
} from '@/routes/admin/content';
import { publishedAtInstant } from '../../pages/admin/content/publishForm';
/**
 * The lifecycle of an entry: every button is one Action with its own events.
 * `transitions` comes from the server, so the console cannot offer a move the
 * Actions would refuse.
 */
const props = defineProps<{
    entryId: string;
    publishedAt: string | null;
    transitions: string[];
    isAnnouncement: boolean;
}>();

/** Empty means "now"; a future moment schedules instead of publishing. */
const publishAt = ref('');
// Unticked publishes an announcement silently: no in-app notice, no mail.
const notifyOnPublish = ref(true);

const publishLabel = computed<string>(() =>
    publishAt.value === '' ? trans('Publish') : trans('Schedule publication'),
);

function publish(): void {
    router.post(
        publishEntry(props.entryId).url,
        // An instant with an offset, never the wall-clock digits: the server
        // cannot know whose clock they were typed on (#246).
        {
            publishedAt: publishedAtInstant(publishAt.value),
            notify: notifyOnPublish.value,
        },
        { preserveScroll: true },
    );
}

function unpublish(): void {
    router.post(
        unpublishEntry(props.entryId).url,
        {},
        { preserveScroll: true },
    );
}

function archive(): void {
    router.post(archiveEntry(props.entryId).url, {}, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Publication') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                <template v-if="publishedAt">
                    {{
                        $t('Live from :time.', {
                            time: formatDateTime(publishedAt, withZoneName),
                        })
                    }}
                </template>
                <template v-else>{{ $t('Never published.') }}</template>
            </p>

            <div v-if="transitions.includes('publish')" class="grid gap-2">
                <DateTimeField
                    id="entry-publish-at"
                    v-model="publishAt"
                    :label="$t('Publish at (leave empty for now)')"
                />
                <div v-if="isAnnouncement" class="flex items-center gap-2">
                    <Checkbox
                        id="entry-notify-on-publish"
                        :model-value="notifyOnPublish"
                        @update:model-value="
                            (value: boolean | 'indeterminate') => {
                                notifyOnPublish = value === true;
                            }
                        "
                    />
                    <Label for="entry-notify-on-publish">{{
                        $t('Notify (in-app and by mail)')
                    }}</Label>
                </div>
                <Button @click="publish">
                    {{ publishLabel }}
                </Button>
            </div>

            <Button
                v-if="transitions.includes('unpublish')"
                variant="outline"
                @click="unpublish"
            >
                {{ $t('Unpublish') }}
            </Button>

            <Button
                v-if="transitions.includes('archive')"
                variant="outline"
                @click="archive"
            >
                {{ $t('Archive') }}
            </Button>

            <p v-if="transitions.length === 0" class="text-sm text-text-muted">
                {{ $t('Archived entries stay as they are.') }}
            </p>
        </CardContent>
    </Card>
</template>

<script setup lang="ts">
import { Archive, ArchiveRestore, Check } from '@lucide/vue';
import NoticeAcknowledgement from '@/components/notices/NoticeAcknowledgement.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import { acknowledge as notificationsAcknowledge } from '@/routes/notifications';

/**
 * One row of the notification inbox page (`notifications/Index`): title, plain
 * text body, time, an acknowledgement for a notice, and the row's buttons. The
 * buttons only say what was asked; the page owns the requests and the focus
 * that follows a row leaving the list. The root stays an `li`: the page looks
 * rows up as `li` and focuses the first `button` inside.
 */
const props = defineProps<{
    notification: Konventix.Messaging.Data.NotificationData;
    view: 'inbox' | 'archive';
}>();

defineEmits<{
    read: [];
    archive: [];
    unarchive: [];
}>();

/** Notification bodies are stored as HTML; the list shows plain text. */
function plainBody(body: string): string {
    return body.replace(/<[^>]*>/g, '');
}
</script>

<template>
    <li
        class="flex items-start gap-3 rounded-surfaces-panel edge-surfaces border-border bg-surface p-4"
        :class="{ 'border-l-2 border-l-accent': !props.notification.readAt }"
    >
        <div class="flex min-w-0 flex-1 flex-col gap-1">
            <component
                :is="props.notification.url ? 'a' : 'span'"
                :href="props.notification.url ?? undefined"
                class="font-medium text-text"
                :class="{ 'hover:underline': props.notification.url }"
            >
                {{ props.notification.title }}
            </component>
            <p class="text-sm text-text-muted">
                {{ plainBody(props.notification.body) }}
            </p>
            <p class="text-xs text-text-muted">
                {{ formatDateTime(props.notification.createdAt) }}
            </p>
            <!-- #649 AP3 (D-NTF-04): a notice row carries its acknowledgement. -->
            <div v-if="props.notification.notice" class="pt-1">
                <NoticeAcknowledgement
                    :state="props.notification.notice"
                    :url="
                        notificationsAcknowledge({
                            notification: props.notification.id,
                        }).url
                    "
                />
            </div>
        </div>
        <template v-if="props.view === 'inbox'">
            <Button
                v-if="!props.notification.readAt"
                variant="ghost"
                size="icon"
                :aria-label="
                    $t('Mark “:title” as read', {
                        title: props.notification.title,
                    })
                "
                @click="$emit('read')"
            >
                <Check class="size-4" />
            </Button>
            <Button
                variant="ghost"
                size="icon"
                :aria-label="
                    $t('Archive “:title”', {
                        title: props.notification.title,
                    })
                "
                @click="$emit('archive')"
            >
                <Archive class="size-4" />
            </Button>
        </template>
        <Button
            v-else
            variant="ghost"
            size="icon"
            :aria-label="
                $t('Move “:title” back to the inbox', {
                    title: props.notification.title,
                })
            "
            @click="$emit('unarchive')"
        >
            <ArchiveRestore class="size-4" />
        </Button>
    </li>
</template>

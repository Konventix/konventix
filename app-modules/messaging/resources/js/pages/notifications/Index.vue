<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Archive, ArchiveRestore, Check, Settings } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { nextTick, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import { edit as notificationSettings } from '@/routes/notification-preferences';
import {
    acknowledge as notificationsAcknowledge,
    archive as notificationsArchive,
    archiveRead as notificationsArchiveRead,
    index as notificationsIndex,
    read as notificationsRead,
    readAll as notificationsReadAll,
    unarchive as notificationsUnarchive,
} from '@/routes/notifications';
import NoticeAcknowledgement from '../../components/notices/NoticeAcknowledgement.vue';
import { useInboxRevision } from '../../components/useNotificationInbox';

/**
 * The in-app inbox as a page — everything the bell's short list leaves out —
 * with two views (#315): the inbox (read and unread together, newest first: an
 * inbox that hid what you had already read would make "what was that message
 * again?" unanswerable) and the archive. Row and bulk actions go through the
 * same endpoints the bell uses; they answer JSON to its `fetch` and a
 * redirect back to this page's Inertia visit. A change made in another tab
 * arrives as `inbox.changed` and reloads the lists.
 */
type Notification = Konventix.Messaging.Data.NotificationData;

type PaginatedNotifications = {
    data: Notification[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

const props = defineProps<{
    notifications: PaginatedNotifications;
    view: 'inbox' | 'archive';
    unread: number;
    archived: number;
}>();

const revision = useInboxRevision();

watch(revision, () => {
    // A reload keeps scroll and state on its own.
    router.reload({ only: ['notifications', 'unread', 'archived'] });
});

function post(url: string): void {
    router.post(url, {}, { preserveScroll: true });
}

// A row that leaves the list takes the focus with it. After the visit lands,
// the screen reader is told what happened and the focus goes to the next row's
// first button (or the heading when the page is empty).
const announcement = ref('');
const heading = ref<HTMLElement | null>(null);
const rowList = ref<HTMLElement | null>(null);

function afterRowLeft(notification: Notification, message: string): void {
    const index = props.notifications.data.findIndex(
        (entry) => entry.id === notification.id,
    );

    announcement.value = message;

    void nextTick(() => {
        const rows = rowList.value?.querySelectorAll<HTMLElement>('li');
        const next = rows?.[Math.min(Math.max(index, 0), rows.length - 1)];

        (next?.querySelector<HTMLElement>('button') ?? heading.value)?.focus();
    });
}

function archive(notification: Notification): void {
    router.post(
        notificationsArchive({ notification: notification.id }).url,
        {},
        {
            preserveScroll: true,
            onSuccess: () =>
                afterRowLeft(
                    notification,
                    trans('Archived “:title”', { title: notification.title }),
                ),
        },
    );
}

function unarchive(notification: Notification): void {
    router.delete(
        notificationsUnarchive({ notification: notification.id }).url,
        {
            preserveScroll: true,
            onSuccess: () =>
                afterRowLeft(
                    notification,
                    trans('Moved “:title” back to the inbox', {
                        title: notification.title,
                    }),
                ),
        },
    );
}

function show(view: 'inbox' | 'archive'): void {
    router.get(notificationsIndex().url, view === 'archive' ? { view } : {}, {
        preserveScroll: true,
    });
}

function goToPage(page: number): void {
    router.get(
        notificationsIndex().url,
        props.view === 'archive' ? { view: 'archive', page } : { page },
        { preserveScroll: true, preserveState: true },
    );
}

/** Notification bodies are stored as HTML; the list shows plain text. */
function plainBody(body: string): string {
    return body.replace(/<[^>]*>/g, '');
}

const hasRead = () =>
    props.view === 'inbox' &&
    props.notifications.data.some((notification) => notification.readAt);
</script>

<template>
    <Head :title="$t('Notifications')" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 px-4 py-6">
        <p class="sr-only" role="status">{{ announcement }}</p>
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-col gap-1">
                <h1
                    ref="heading"
                    tabindex="-1"
                    class="text-2xl font-semibold text-text focus:outline-none"
                >
                    {{ $t('Notifications') }}
                </h1>
                <p class="text-sm text-text-muted">
                    <template v-if="props.unread > 0">
                        {{
                            $tChoice(
                                '{1} :count unread|[2,*] :count unread',
                                props.unread,
                            )
                        }}
                    </template>
                    <template v-else>{{ $t('Everything is read.') }}</template>
                </p>
            </div>
            <div class="flex items-center gap-2">
                <Button
                    v-if="props.view === 'inbox' && props.unread > 0"
                    variant="secondary"
                    size="sm"
                    @click="post(notificationsReadAll().url)"
                >
                    <Check class="size-4" />
                    {{ $t('Mark all read') }}
                </Button>
                <Button
                    v-if="hasRead()"
                    variant="secondary"
                    size="sm"
                    @click="post(notificationsArchiveRead().url)"
                >
                    <Archive class="size-4" />
                    {{ $t('Archive read') }}
                </Button>
                <Button variant="outline" size="sm" as-child>
                    <Link :href="notificationSettings()">
                        <Settings class="size-4" />
                        {{ $t('Settings') }}
                    </Link>
                </Button>
            </div>
        </header>

        <div
            class="flex gap-2"
            role="group"
            :aria-label="$t('Notification views')"
        >
            <Button
                type="button"
                :variant="props.view === 'inbox' ? 'default' : 'outline'"
                :aria-pressed="props.view === 'inbox'"
                @click="show('inbox')"
            >
                {{ $t('Inbox') }}
            </Button>
            <Button
                type="button"
                :variant="props.view === 'archive' ? 'default' : 'outline'"
                :aria-pressed="props.view === 'archive'"
                @click="show('archive')"
            >
                {{ $t('Archive') }} ({{ props.archived }})
            </Button>
        </div>

        <p
            v-if="props.notifications.data.length === 0"
            class="rounded-surfaces-panel edge-surfaces border-border bg-surface px-4 py-12 text-center text-sm text-text-muted"
        >
            {{
                props.view === 'archive'
                    ? $t('Nothing archived yet.')
                    : $t('Nothing here yet.')
            }}
        </p>

        <ul v-else ref="rowList" class="flex flex-col gap-2">
            <li
                v-for="notification in props.notifications.data"
                :key="notification.id"
                class="flex items-start gap-3 rounded-surfaces-panel edge-surfaces border-border bg-surface p-4"
                :class="{ 'border-l-2 border-l-accent': !notification.readAt }"
            >
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    <component
                        :is="notification.url ? 'a' : 'span'"
                        :href="notification.url ?? undefined"
                        class="font-medium text-text"
                        :class="{ 'hover:underline': notification.url }"
                    >
                        {{ notification.title }}
                    </component>
                    <p class="text-sm text-text-muted">
                        {{ plainBody(notification.body) }}
                    </p>
                    <p class="text-xs text-text-muted">
                        {{ formatDateTime(notification.createdAt) }}
                    </p>
                    <!-- #649 AP3 (D-NTF-04): a notice row carries its acknowledgement. -->
                    <div v-if="notification.notice" class="pt-1">
                        <NoticeAcknowledgement
                            :state="notification.notice"
                            :url="
                                notificationsAcknowledge({
                                    notification: notification.id,
                                }).url
                            "
                        />
                    </div>
                </div>
                <template v-if="props.view === 'inbox'">
                    <Button
                        v-if="!notification.readAt"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('Mark “:title” as read', {
                                title: notification.title,
                            })
                        "
                        @click="
                            post(
                                notificationsRead({
                                    notification: notification.id,
                                }).url,
                            )
                        "
                    >
                        <Check class="size-4" />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('Archive “:title”', {
                                title: notification.title,
                            })
                        "
                        @click="archive(notification)"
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
                            title: notification.title,
                        })
                    "
                    @click="unarchive(notification)"
                >
                    <ArchiveRestore class="size-4" />
                </Button>
            </li>
        </ul>

        <nav
            v-if="props.notifications.last_page > 1"
            class="flex items-center justify-between"
            :aria-label="$t('Notification pages')"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="props.notifications.current_page <= 1"
                @click="goToPage(props.notifications.current_page - 1)"
            >
                {{ $t('Previous') }}
            </Button>
            <span class="text-sm text-text-muted">
                {{
                    $t('Showing :from–:to of :total', {
                        from: String(props.notifications.from ?? 0),
                        to: String(props.notifications.to ?? 0),
                        total: String(props.notifications.total),
                    })
                }}
            </span>
            <Button
                variant="outline"
                size="sm"
                :disabled="
                    props.notifications.current_page >=
                    props.notifications.last_page
                "
                @click="goToPage(props.notifications.current_page + 1)"
            >
                {{ $t('Next') }}
            </Button>
        </nav>
    </div>
</template>

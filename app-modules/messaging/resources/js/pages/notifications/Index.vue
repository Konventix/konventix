<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Archive, Check, Settings } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { nextTick, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import type { Paginated } from '@/composables/useDataTable';
import { edit as notificationSettings } from '@/routes/notification-preferences';
import {
    archive as notificationsArchive,
    archiveRead as notificationsArchiveRead,
    index as notificationsIndex,
    read as notificationsRead,
    readAll as notificationsReadAll,
    unarchive as notificationsUnarchive,
} from '@/routes/notifications';
import NotificationPager from '../../components/NotificationPager.vue';
import NotificationRow from '../../components/NotificationRow.vue';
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

const props = defineProps<{
    notifications: Paginated<Notification>;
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
            <NotificationRow
                v-for="notification in props.notifications.data"
                :key="notification.id"
                :notification="notification"
                :view="props.view"
                @read="
                    post(
                        notificationsRead({ notification: notification.id })
                            .url,
                    )
                "
                @archive="archive(notification)"
                @unarchive="unarchive(notification)"
            />
        </ul>

        <NotificationPager
            v-if="props.notifications.last_page > 1"
            :current-page="props.notifications.current_page"
            :last-page="props.notifications.last_page"
            :from="props.notifications.from"
            :to="props.notifications.to"
            :total="props.notifications.total"
            @page="goToPage"
        />
    </div>
</template>

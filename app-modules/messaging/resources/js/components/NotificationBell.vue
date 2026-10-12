<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Archive, Bell, Check } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { edit as notificationSettings } from '@/routes/notification-preferences';
import {
    archive as notificationsArchive,
    archiveRead as notificationsArchiveRead,
    feed as notificationsFeed,
    index as notificationsIndex,
    read as notificationsRead,
    readAll as notificationsReadAll,
} from '@/routes/notifications';
import {
    badgeText,
    bellLabel,
    inboxSocketKey,
    inboxView,
} from './notificationInbox';
import { useNotificationInbox } from './useNotificationInbox';

/**
 * The in-app inbox bell (ADR-0041 point 6). A view of the page's one inbox
 * (`useNotificationInbox`): the brand shell mounts it twice, mobile and
 * desktop, and both must show the same list and the same count (#294).
 *
 * `shell` picks the trigger's look, because the bell is the one control the
 * two shells share: in the brand bar its neighbours are the round, bordered
 * menu button and account trigger; in the console header it sits next to
 * the `SidebarTrigger`, a ghost button of the same 28px.
 */
withDefaults(
    defineProps<{
        shell?: 'brand' | 'console';
    }>(),
    { shell: 'brand' },
);

const page = usePage();
// The shared auth prop already types the id as a ULID string (ADR-0014,
// ADR-0051 §5) — this stays a conversion rather than a cast for the one
// case that isn't a string: a signed-out visitor, where `user` is null.
const userId = computed<string | undefined>(() => {
    const id = page.props.auth?.user?.id;

    return id === undefined || id === null ? undefined : String(id);
});

// The current brand's Reverb app key, shared by `HandleInertiaRequests`
// (ADR-0025); `null` on the operator console host, whose own application
// (#374) carries no brand's notifications — the feed still loads there, the
// socket is skipped (`inboxSocketKey`). Typed by hand because the
// shared-props declaration in `resources/js/types` carries this key only
// through its index signature.
const reverbKey = computed<string | null>(() =>
    inboxSocketKey(
        page.props.reverb as
            { key?: string | null; app?: string | null } | undefined,
    ),
);

const { inbox, markRead, markAllRead, archive, archiveRead, reload } =
    useNotificationInbox(userId, reverbKey, {
        feed: notificationsFeed().url,
        read: (id) => notificationsRead({ notification: id }).url,
        readAll: notificationsReadAll().url,
        archive: (id) => notificationsArchive({ notification: id }).url,
        archiveRead: notificationsArchiveRead().url,
    });

const view = computed(() => inboxView(inbox));

// Archiving removes the row the focus sits on, and a button that vanishes
// drops focus to the page: tell the screen reader what happened and put the
// focus on the next entry (or the list's heading when none is left).
const announcement = ref('');
const heading = ref<HTMLElement | null>(null);
const list = ref<HTMLElement | null>(null);

async function archiveEntry(notification: {
    id: string;
    title: string;
}): Promise<void> {
    const index = inbox.notifications.findIndex(
        (entry) => entry.id === notification.id,
    );

    announcement.value = trans('Archived “:title”', {
        title: notification.title,
    });

    const archived = archive(notification.id);

    await nextTick();

    const rows = list.value?.querySelectorAll<HTMLElement>(
        '[data-notification-open]',
    );
    const next = rows?.[Math.min(Math.max(index, 0), rows.length - 1)];

    (next ?? heading.value)?.focus();

    await archived;
}

const hasRead = computed(() =>
    inbox.notifications.some((entry) => entry.readAt),
);

/**
 * A notification's URL is a link into this brand, so it stays an Inertia
 * visit — a full load throws the console's whole SPA away for one click. A
 * URL on another origin (a brand's mail can carry one) still navigates.
 */
function open(notification: { id: string; url: string | null }): void {
    void markRead(notification.id);

    if (!notification.url) {
        return;
    }

    const target = new URL(notification.url, window.location.href);

    if (target.origin === window.location.origin) {
        router.visit(target.pathname + target.search + target.hash);
    } else {
        window.location.href = notification.url;
    }
}
</script>

<template>
    <DropdownMenu v-if="userId">
        <DropdownMenuTrigger as-child>
            <button
                v-if="shell === 'brand'"
                type="button"
                class="relative inline-flex size-9 items-center justify-center rounded-controls-pill edge-controls border-border bg-surface text-text-muted shadow-controls-flat transition hover:bg-surface-muted hover:text-text"
                :aria-label="bellLabel(inbox.unread)"
            >
                <Bell class="size-4" />
                <span
                    v-if="inbox.unread > 0"
                    aria-hidden="true"
                    class="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[10px] leading-none font-medium text-on-accent"
                >
                    {{ badgeText(inbox.unread) }}
                </span>
            </button>
            <Button
                v-else
                variant="ghost"
                size="icon"
                class="relative h-7 w-7"
                :aria-label="bellLabel(inbox.unread)"
            >
                <Bell class="size-4" />
                <span
                    v-if="inbox.unread > 0"
                    aria-hidden="true"
                    class="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[10px] leading-none font-medium text-on-accent"
                >
                    {{ badgeText(inbox.unread) }}
                </span>
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent
            align="end"
            class="w-[min(20rem,calc(100vw-1rem))] p-0"
        >
            <div
                class="flex items-center justify-between border-b border-border px-3 py-2"
            >
                <span
                    ref="heading"
                    tabindex="-1"
                    class="text-sm font-medium focus:outline-none"
                    >{{ $t('Notifications') }}</span
                >
                <div class="flex items-center gap-1">
                    <Button
                        v-if="inbox.unread > 0"
                        variant="ghost"
                        size="sm"
                        class="h-auto px-2 py-1 text-xs"
                        @click="markAllRead"
                    >
                        {{ $t('Mark all read') }}
                    </Button>
                    <Button
                        v-if="hasRead"
                        variant="ghost"
                        size="sm"
                        class="h-auto px-2 py-1 text-xs"
                        @click="archiveRead"
                    >
                        {{ $t('Archive read') }}
                    </Button>
                </div>
            </div>
            <div ref="list" class="max-h-96 overflow-y-auto">
                <p class="sr-only" role="status">{{ announcement }}</p>
                <p
                    v-if="view === 'loading'"
                    class="px-3 py-6 text-center text-sm text-text-muted"
                    role="status"
                >
                    {{ $t('Loading…') }}
                </p>
                <div
                    v-else-if="view === 'failed'"
                    class="flex flex-col items-center gap-2 px-3 py-6 text-center"
                >
                    <p class="text-sm text-danger" role="alert">
                        {{ $t('Notifications could not be loaded.') }}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        class="h-auto px-3 py-1 text-xs"
                        @click="reload"
                    >
                        {{ $t('Retry') }}
                    </Button>
                </div>
                <p
                    v-else-if="view === 'empty'"
                    class="px-3 py-6 text-center text-sm text-text-muted"
                >
                    {{ $t('Nothing here yet.') }}
                </p>
                <div
                    v-for="notification in inbox.notifications"
                    :key="notification.id"
                    class="flex items-start gap-1 border-b border-border last:border-b-0 hover:bg-subtle"
                >
                    <button
                        type="button"
                        class="min-w-0 flex-1 px-3 py-2 text-left"
                        data-notification-open
                        @click="open(notification)"
                    >
                        <span class="flex items-start gap-2">
                            <span
                                class="mt-1.5 size-2 shrink-0 rounded-full"
                                :class="
                                    notification.readAt
                                        ? 'bg-transparent'
                                        : 'bg-accent'
                                "
                            />
                            <span class="min-w-0">
                                <span
                                    class="block truncate text-sm"
                                    :class="
                                        notification.readAt
                                            ? 'text-text-muted'
                                            : 'font-medium'
                                    "
                                >
                                    {{ notification.title }}
                                </span>
                                <span
                                    class="block truncate text-xs text-text-muted"
                                    v-text="
                                        notification.body.replace(
                                            /<[^>]*>/g,
                                            '',
                                        )
                                    "
                                />
                            </span>
                        </span>
                    </button>
                    <!--
                        Dismissing one entry without opening it. Icon-only, so
                        it carries its own accessible name (BFSG/WCAG 4.1.2)
                        and names WHICH notification it clears — a list of
                        twenty identical "Mark as read" buttons tells a screen
                        reader user nothing.
                    -->
                    <button
                        v-if="!notification.readAt"
                        type="button"
                        class="mt-1.5 mr-0 inline-flex size-9 shrink-0 items-center justify-center rounded-controls text-text-muted transition hover:bg-surface-muted hover:text-text"
                        :aria-label="
                            $t('Mark “:title” as read', {
                                title: notification.title,
                            })
                        "
                        @click="markRead(notification.id)"
                    >
                        <Check class="size-4" />
                    </button>
                    <button
                        type="button"
                        class="mt-1.5 mr-2 inline-flex size-9 shrink-0 items-center justify-center rounded-controls text-text-muted transition hover:bg-surface-muted hover:text-text"
                        :aria-label="
                            $t('Archive “:title”', {
                                title: notification.title,
                            })
                        "
                        @click="archiveEntry(notification)"
                    >
                        <Archive class="size-4" />
                    </button>
                </div>
            </div>
            <div
                class="flex items-center justify-between border-t border-border px-3 py-2"
            >
                <Link
                    :href="notificationsIndex()"
                    class="text-xs font-medium text-text hover:underline"
                >
                    {{ $t('All notifications') }}
                </Link>
                <Link
                    :href="notificationSettings()"
                    class="text-xs text-text-muted hover:text-text"
                >
                    {{ $t('Settings') }}
                </Link>
            </div>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

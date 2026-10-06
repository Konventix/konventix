<script setup lang="ts">
import { Flag } from '@lucide/vue';
import { nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { Button } from '@/components/ui/button';
import type { RoomDeskActions } from './deskActions';
import LiveAnnouncer from './LiveAnnouncer.vue';
import RoomCompose from './RoomCompose.vue';
import RoomLineModeration from './RoomLineModeration.vue';
import { systemLineText } from './systemLines';
import { useRoomPresence } from './useRoomPresence';
import type { RoomWallEndpoints } from './useRoomWall';
import { announceLine, useRoomWall } from './useRoomWall';
import type { WallEntry, WallLine } from './wall';
import { isTombstone, newestId } from './wall';
import WallLineItem from './WallLine.vue';

/**
 * One room's wall (spec A6, D-CHT-09): the event room page and the
 * competition and match panels draw this one component. It fills the panel
 * it is put in — the caller sizes the panel, the wall takes `h-full` (#324,
 * no fixed `h-[60vh]`) — and keeps optimistic send, catch-up on
 * `subscribed`/reconnect and the 15 s poll fallback (`useRoomWall`).
 *
 * Screen readers hear only what arrives live — a line from somebody else, a
 * lock, a mute — from one dedicated `aria-live` region (`LiveAnnouncer`);
 * the list itself is not live, so opening the wall or a catch-up batch is
 * never read out, and neither is the viewer's own line (#324). A lock, a
 * close, a reopen and a mute switch the compose box without a reload
 * (#352); the page that owns the presence heartbeat hands the beat's state
 * to `applyServerState`, which heals a push the socket dropped. The newest
 * line is marked read only while the wall is on screen (an
 * `IntersectionObserver` on the wall: a hidden tab panel or a panel scrolled
 * away does not count) and the browser tab is visible, at most once per 10 s
 * (A7.1). The scroll region is focusable so the keyboard can scroll it. A
 * line without an author (game line of an unlinked player, system line) and
 * the viewer's own line have no report button.
 *
 * **Desk mode** (`desk`, spec A7.2) is the console's inbox panel: no room
 * channel (the admin host cannot join a brand app's channels; the wall polls
 * and the inbox's pings bump `refreshKey`, which catches up), no presence
 * beat, and per line the desk's own moderation (`RoomLineModeration`:
 * remove, mute the author) instead of the report button. The lock lives
 * above the wall (`RoomLockToggle`).
 */
const props = withDefaults(
    defineProps<{
        wall: Konventix.Community.Data.ShoutboxWallData;
        endpoints: RoomWallEndpoints;
        viewerId: string;
        sideNames?: Record<string, string>;
        reportable?: boolean;
        /** The room's subject takes no lines (a finished match); pushes ignore it, the heartbeat reopens it. */
        readOnly?: boolean;
        /** A line under the composer while the viewer can write (A4.2). */
        composerHint?: string | null;
        /** Beat presence from here (a panel with no list of its own). */
        presenceUrl?: string;
        /** Console desk mode (spec A7.2): inline moderation, no room channel (the admin host cannot join brand-app channels). */
        desk?: boolean;
        /** Desk mode: Community's console moderation URLs for this room. */
        deskActions?: RoomDeskActions | null;
        /** Bumped by the desk inbox when a ping names this room: catch up after the cursor. */
        refreshKey?: number;
    }>(),
    {
        sideNames: () => ({}),
        reportable: false,
        readOnly: false,
        composerHint: null,
        desk: false,
        deskActions: null,
        refreshKey: 0,
    },
);

const hintId = useId();

const emit = defineEmits<{ report: [line: WallLine]; gone: [] }>();

function announce(line: WallLine): string {
    if (line.source === 'system') {
        return systemLineText(
            line.systemKind ?? '',
            line.params ?? {},
            props.sideNames,
        );
    }

    return announceLine(line);
}

const {
    entries,
    pending,
    hasOlder,
    loadingOlder,
    refusal,
    remaining,
    canWrite,
    notice,
    pushState,
    post,
    loadOlder,
    announcements,
    applyServerState,
    markSeen,
    catchUp,
} = useRoomWall(props.wall, props.endpoints, {
    announce,
    readOnly: props.readOnly,
    viewerId: props.viewerId === '' ? undefined : props.viewerId,
    subscribe: !props.desk,
});

watch(
    () => props.refreshKey,
    () => void catchUp(),
);

// A panel that has no presence list of its own still beats (spec A5,
// Review Focus 1): the beat keeps the wall's lock/mute state honest and a
// 404 tells the panel this person may no longer read the room.
if (props.presenceUrl !== undefined) {
    useRoomPresence(
        [],
        { beat: props.presenceUrl, leave: props.presenceUrl },
        {
            roomId: props.wall.roomId,
            onState: applyServerState,
            onGone: () => emit('gone'),
        },
    );
}

defineExpose({ applyServerState });

/** The line a reader may report: somebody else's, with an author to report. */
function reportableLine(entry: WallEntry): WallLine | null {
    if (
        !props.reportable ||
        isTombstone(entry) ||
        entry.source === 'system' ||
        entry.authorUserId === null ||
        entry.authorUserId === props.viewerId
    ) {
        return null;
    }

    return entry;
}

/** Desk mode: a line the desk may remove or mute — not a tombstone or a system line. */
function deskLine(entry: WallEntry): WallLine | null {
    if (
        !props.desk ||
        props.deskActions === null ||
        isTombstone(entry) ||
        entry.source === 'system'
    ) {
        return null;
    }

    return entry;
}

/**
 * A removed line becomes a tombstone and the control that was focused goes
 * with it: the desk lands on the wall's scroll region, where the keyboard
 * can carry on.
 */
async function afterModeration(): Promise<void> {
    await catchUp();
    await nextTick();
    scroller.value?.focus({ preventScroll: true });
}

function report(entry: WallEntry): void {
    const line = reportableLine(entry);

    if (line !== null) {
        emit('report', line);
    }
}

const root = ref<HTMLElement | null>(null);
const scroller = ref<HTMLElement | null>(null);
const sentinel = ref<HTMLElement | null>(null);
let olderObserver: IntersectionObserver | null = null;
let viewportObserver: IntersectionObserver | null = null;

/** Whether the wall is on screen; true where the browser cannot tell. */
const onScreen = ref(false);

function seeIfShown(): void {
    if (onScreen.value) {
        markSeen();
    }
}

function nearBottom(): boolean {
    const element = scroller.value;

    return (
        element === null ||
        element.scrollHeight - element.scrollTop - element.clientHeight < 80
    );
}

function toBottom(): void {
    if (scroller.value !== null) {
        scroller.value.scrollTop = scroller.value.scrollHeight;
    }
}

/** Upward pages keep the reader where they were. */
async function older(): Promise<void> {
    const element = scroller.value;
    const fromBottom =
        element === null ? 0 : element.scrollHeight - element.scrollTop;

    await loadOlder();
    await nextTick();

    if (element !== null) {
        element.scrollTop = element.scrollHeight - fromBottom;
    }
}

// A new line follows the reader down only if they were already at the
// bottom; somebody scrolled up to read is left alone.
watch(
    () => [entries.value[entries.value.length - 1]?.id, pending.value.length],
    async () => {
        const follow = nearBottom();
        await nextTick();

        if (follow) {
            toBottom();
        }
    },
);

watch(() => newestId(entries.value), seeIfShown);

onMounted(() => {
    toBottom();
    document.addEventListener('visibilitychange', seeIfShown);

    if (typeof IntersectionObserver === 'undefined') {
        onScreen.value = true;
        seeIfShown();

        return;
    }

    if (root.value !== null) {
        viewportObserver = new IntersectionObserver((seen) => {
            onScreen.value = seen.some((entry) => entry.isIntersecting);
            seeIfShown();
        });
        viewportObserver.observe(root.value);
    }

    if (sentinel.value !== null) {
        olderObserver = new IntersectionObserver(
            (seen) => {
                if (seen.some((entry) => entry.isIntersecting)) {
                    void older();
                }
            },
            { root: scroller.value },
        );
        olderObserver.observe(sentinel.value);
    }
});

onBeforeUnmount(() => {
    olderObserver?.disconnect();
    viewportObserver?.disconnect();
    document.removeEventListener('visibilitychange', seeIfShown);
});
</script>

<template>
    <div ref="root" class="flex h-full min-h-0 flex-col gap-3">
        <div
            ref="scroller"
            tabindex="0"
            :aria-label="$t('Message history')"
            class="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
        >
            <div ref="sentinel" aria-hidden="true" />
            <Button
                v-if="hasOlder"
                type="button"
                variant="ghost"
                size="sm"
                class="self-center"
                :disabled="loadingOlder"
                @click="older"
            >
                {{ $t('Load older messages') }}
            </Button>
            <p
                v-if="entries.length === 0 && pending.length === 0"
                class="text-sm text-text-muted"
            >
                {{ $t("It's quiet here so far. Write the first message.") }}
            </p>
            <ul class="flex flex-col gap-3">
                <WallLineItem
                    v-for="entry in entries"
                    :key="entry.id"
                    :entry="entry"
                    :side-names="props.sideNames"
                >
                    <template v-if="deskLine(entry) !== null" #actions>
                        <RoomLineModeration
                            class="ml-auto"
                            :line="entry as WallLine"
                            :author-name="
                                (entry as WallLine).authorDisplayName ??
                                (entry as WallLine).authorLabel
                            "
                            :actions="props.deskActions as RoomDeskActions"
                            @changed="afterModeration"
                        />
                    </template>
                    <template
                        v-else-if="reportableLine(entry) !== null"
                        #actions
                    >
                        <button
                            type="button"
                            class="ml-auto text-text-muted hover:text-text focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                            :aria-label="$t('Report message')"
                            @click="report(entry)"
                        >
                            <Flag class="size-3.5" aria-hidden="true" />
                        </button>
                    </template>
                </WallLineItem>
                <li
                    v-for="line in pending"
                    :key="line.key"
                    class="text-sm text-text-muted"
                >
                    {{ line.body }}
                    <span class="text-xs">{{ $t('(sending …)') }}</span>
                </li>
            </ul>
        </div>

        <LiveAnnouncer :messages="announcements" />

        <RoomCompose
            :can-write="canWrite"
            :notice="notice"
            :refusal="refusal"
            :remaining="remaining"
            :max-length="props.wall.maxLength"
            :send="post"
            :described-by="props.composerHint && canWrite ? hintId : undefined"
        />

        <p
            v-if="props.composerHint && canWrite"
            :id="hintId"
            class="text-xs text-text-muted"
        >
            {{ props.composerHint }}
        </p>

        <p
            v-if="pushState === 'down' && !props.desk"
            class="text-xs text-text-muted"
            role="status"
        >
            {{
                $t(
                    'Live updates are paused; new messages appear every few seconds.',
                )
            }}
        </p>
    </div>
</template>

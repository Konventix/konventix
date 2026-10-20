<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { desk as deskRoute } from '@/routes/admin/competitions';
import {
    filterRooms,
    isPingFor,
    sideNameMap,
    waitingCount,
} from '../../../../components/admin/desk/inbox/inboxFilter';
import type {
    DeskPing,
    InboxFilter,
    InboxRoom,
} from '../../../../components/admin/desk/inbox/inboxFilter';
import InboxRoomList from '../../../../components/admin/desk/inbox/InboxRoomList.vue';
import { useDeskInboxFeed } from '../../../../components/admin/desk/inbox/useDeskInboxFeed';
import ServerResultQueue from '../../../../components/admin/desk/ServerResultQueue.vue';

/**
 * The desk's chat inbox (spec A7.2): the competition's rooms on the left,
 * filtered Live / Waiting / Unread / All, and the open room on the right as
 * Community's `community/rooms/DeskRoomPanel` — `RoomWall` in desk mode:
 * role chips, remove with a reason, mute the author, lock and unlock, and a
 * line from the desk (relayed as `[Orga]` on a live CS2 match). Rendered by
 * its registered name, never imported (`moduleImports.test.ts`); the
 * controller already refused a brand without Community. A waiting
 * game-server result is confirmed or rejected here too. Live through the
 * desk channel, with a 15-second poll.
 */
const props = defineProps<{
    inbox: Konventix.Competition.Data.DeskInboxData;
}>();

const refreshKey = ref(0);
const selectedKey = ref<string | null>(
    props.inbox.rooms[0] === undefined ? null : keyOf(props.inbox.rooms[0]),
);
const filter = ref<InboxFilter>('all');

function keyOf(room: InboxRoom): string {
    return `${room.kind}:${room.subjectId}`;
}

const { inbox, live, refetch } = useDeskInboxFeed(
    props.inbox,
    (ping: DeskPing) => {
        if (current.value !== null && isPingFor(current.value, ping)) {
            refreshKey.value++;
        }
    },
);

// A confirm or reject on the open result comes back as a new page.
watch(
    () => props.inbox,
    () => void refetch(),
);

const shown = computed(() => filterRooms(inbox.value.rooms, filter.value));

const current = computed(
    () =>
        inbox.value.rooms.find((room) => keyOf(room) === selectedKey.value) ??
        null,
);

const deskRoomPanel = resolveRegisteredComponent(
    'community/rooms/DeskRoomPanel',
);

const filters = computed<{ value: InboxFilter; label: string }[]>(() => [
    { value: 'live', label: trans('Playing now') },
    { value: 'waiting', label: trans('Waiting') },
    { value: 'unread', label: trans('Unread') },
    { value: 'all', label: trans('Every room') },
]);
</script>

<template>
    <Head :title="$t('Chat inbox')" />

    <div class="flex flex-col gap-4 p-4">
        <Heading :title="$t('Chat inbox')" :description="inbox.name" />

        <nav
            class="flex flex-wrap items-center gap-4 text-sm"
            :aria-label="$t('Competition')"
        >
            <Link
                v-if="inbox.canOpenDesk"
                :href="deskRoute(inbox.competitionId).url"
                class="underline underline-offset-4 hover:text-accent"
                >{{ $t('Tournament desk') }}</Link
            >
            <span role="status" class="text-text-muted">{{
                live ? $t('Live') : $t('Refreshing every 15 seconds')
            }}</span>
        </nav>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-[22rem_1fr]">
            <section class="flex flex-col gap-3" :aria-label="$t('Rooms')">
                <div
                    class="flex flex-wrap gap-2"
                    role="group"
                    :aria-label="$t('Filter rooms')"
                >
                    <button
                        v-for="each in filters"
                        :key="each.value"
                        type="button"
                        class="rounded-md border border-border px-3 py-1 text-sm focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                        :class="
                            filter === each.value
                                ? 'bg-accent text-on-accent'
                                : 'bg-surface text-text'
                        "
                        :aria-pressed="filter === each.value"
                        @click="filter = each.value"
                    >
                        {{ each.label }}
                        <template v-if="each.value === 'waiting'"
                            >({{ waitingCount(inbox.rooms) }})</template
                        >
                    </button>
                </div>

                <p
                    v-if="shown.length === 0"
                    class="text-sm text-text-muted"
                    role="status"
                >
                    {{ $t('No room matches this filter.') }}
                </p>

                <InboxRoomList
                    :rooms="shown"
                    :selected="selectedKey"
                    @select="(room) => (selectedKey = keyOf(room))"
                />
            </section>

            <section
                class="flex min-h-[28rem] flex-col gap-3"
                :aria-label="$t('Open room')"
            >
                <ServerResultQueue
                    v-if="current?.serverResult"
                    :results="[current.serverResult]"
                    :matches="[]"
                    :can-record="inbox.canRecord"
                    :heading="false"
                />

                <component
                    :is="deskRoomPanel"
                    v-if="deskRoomPanel !== null && current !== null"
                    :key="selectedKey ?? ''"
                    :kind="current.kind"
                    :subject-id="current.subjectId"
                    :side-names="sideNameMap(current)"
                    :refresh-key="refreshKey"
                />
            </section>
        </div>
    </div>
</template>

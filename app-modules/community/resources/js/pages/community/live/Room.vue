<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import RoomController from '@/actions/Konventix/Community/Http/Controllers/RoomController';
import ReportController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReportController';
import Heading from '@/components/Heading.vue';
import ReportDialog from '@/components/interactions/ReportDialog.vue';
import { hub } from '@/routes/platform';
import PresenceList from '../../../components/rooms/PresenceList.vue';
import RoomWall from '../../../components/rooms/RoomWall.vue';
import { useRoomPresence } from '../../../components/rooms/useRoomPresence';
import type { WallLine } from '../../../components/rooms/wall';

/**
 * The event's room at `/live/shoutbox` (design §8): the full-height wall,
 * who is here, and scrolling upward into what was said before. Admitted
 * participants only — the controller answers everyone else with a 404
 * before this renders. Speaks from the catalog (ADR-0068).
 *
 * The wall is `RoomWall` (`components/rooms/`), the same one the
 * competition and match panels draw; it fills the section this page sizes
 * to the viewport (#324). This page adds the presence heartbeat and the
 * report dialog.
 */
const props = defineProps<{
    room: Konventix.Community.Data.ShoutboxRoomData;
}>();

const page = usePage();
const viewerId = computed(() => String(page.props.auth?.user?.id ?? ''));

const wallRef = ref<{
    applyServerState: (
        state: Konventix.Community.Data.RoomLiveStateData,
    ) => void;
} | null>(null);

const applyServerState = (
    state: Konventix.Community.Data.RoomLiveStateData,
): void => wallRef.value?.applyServerState(state);

const { presence, hubVisitors } = useRoomPresence(
    props.room.presence,
    {
        beat: RoomController.presence().url,
        leave: RoomController.leave().url,
    },
    {
        roomId: props.room.wall.roomId,
        onState: applyServerState,
        // The server says this account may no longer read the room (a
        // withdrawn entrant, a roster change, access ended): close it.
        onGone: () => {
            toast.error(trans('You can no longer read this chat.'));
            router.visit(hub().url);
        },
    },
);

const reporting = ref<WallLine | null>(null);
</script>

<template>
    <Head :title="$t('Shoutbox')" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 px-4 py-8 sm:px-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                as="h1"
                :title="$t('Shoutbox')"
                :description="props.room.eventName ?? undefined"
            />
            <Link
                :href="hub().url"
                class="text-sm text-accent underline-offset-4 hover:underline"
            >
                {{ $t('Back to the live hub') }}
            </Link>
        </div>

        <div class="grid grid-cols-1 gap-6 md:grid-cols-[1fr_16rem]">
            <section
                class="flex h-[calc(100dvh-14rem)] min-h-96 flex-col"
                :aria-label="$t('Messages')"
            >
                <RoomWall
                    ref="wallRef"
                    :wall="props.room.wall"
                    :endpoints="{
                        messages: RoomController.messages().url,
                        post: RoomController.store().url,
                    }"
                    :viewer-id="viewerId"
                    reportable
                    @report="reporting = $event"
                />
            </section>

            <aside class="flex flex-col gap-3">
                <PresenceList
                    :presence="presence"
                    :hub-visitors="hubVisitors"
                />
            </aside>
        </div>

        <ReportDialog
            :open="reporting !== null"
            :url="
                reporting
                    ? ReportController.subject([
                          'community',
                          'message',
                          reporting.id,
                      ]).url
                    : null
            "
            :excerpt="reporting?.body ?? null"
            @close="reporting = null"
        />
    </div>
</template>

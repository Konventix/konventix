<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import {
    lines,
    lock,
    mute,
    post,
    read,
    remove,
    unlock,
} from '@/routes/admin/rooms';
import type { RoomDeskActions } from './deskActions';
import RoomLockToggle from './RoomLockToggle.vue';
import RoomWall from './RoomWall.vue';
import { roomRequest } from './useRoomWall';

/**
 * Community's room panel for the console's desk inbox (spec A7.2): the room
 * as `admin.rooms.lines` answers it (the same `RoomSnapshotData` as the
 * participant route), drawn by the one `RoomWall` in desk mode. The lock
 * toggle sits above the wall and reloads the snapshot (its
 * `readOnlyReason` is the lock state). Competition renders this by its
 * registered name and passes only the room's kind and subject.
 */
const props = withDefaults(
    defineProps<{
        kind: string;
        subjectId: string;
        sideNames?: Record<string, string>;
        refreshKey?: number;
    }>(),
    { sideNames: () => ({}), refreshKey: 0 },
);

const page = usePage();
const viewerId = computed(() => String(page.props.auth?.user?.id ?? ''));
const room = { kind: props.kind, subject: props.subjectId };

const endpoints = {
    messages: lines(room).url,
    post: post(room).url,
    read: read(room).url,
};

const deskActions: RoomDeskActions = {
    remove: (messageId) => remove({ ...room, message: messageId }).url,
    mute: (userId) => mute({ ...room, user: userId }).url,
    lock: lock(room).url,
    unlock: unlock(room).url,
};

const snapshot = ref<Konventix.Community.Data.RoomSnapshotData | null>(null);
const failed = ref(false);
const loads = ref(0);

async function load(): Promise<void> {
    try {
        // A same-origin console route (Wayfinder).
        // gitlab-advanced-sast-exclude
        const response = await fetch(endpoints.messages, roomRequest('get'));

        if (response.ok) {
            snapshot.value =
                (await response.json()) as Konventix.Community.Data.RoomSnapshotData;
            failed.value = false;
            loads.value++;
        } else {
            failed.value = true;
        }
    } catch {
        failed.value = true;
    }
}

onMounted(load);
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col gap-3">
        <RoomLockToggle
            v-if="snapshot && snapshot.canModerate"
            :locked="snapshot.readOnlyReason === 'locked'"
            :actions="deskActions"
            @changed="load"
        />
        <RoomWall
            v-if="snapshot"
            :key="loads"
            class="min-h-0 flex-1"
            :wall="snapshot"
            :endpoints="endpoints"
            :viewer-id="viewerId"
            :side-names="props.sideNames"
            desk
            :desk-actions="deskActions"
            :refresh-key="props.refreshKey"
        />
        <p v-else-if="failed" class="text-sm text-text-muted" role="status">
            {{ $t('The chat could not be loaded.') }}
        </p>
        <p v-else class="text-sm text-text-muted">
            {{ $t('Loading the chat …') }}
        </p>
    </div>
</template>

<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import ReportController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReportController';
import ReportDialog from '@/components/interactions/ReportDialog.vue';
import RoomWall from './RoomWall.vue';
import { roomRequest } from './useRoomWall';
import type { WallLine } from './wall';

/**
 * Community's room panel on another module's page (spec A6), contributed
 * through a UI slot: the host page decided this viewer may read the room;
 * the panel opens it (`RoomSnapshotData`) and draws the one `RoomWall`.
 * `id="chat"` is the anchor Next games links to. The panel sizes the wall
 * (#324: the wall fills it).
 */
const props = withDefaults(
    defineProps<{
        kind: string;
        subjectId: string;
        messagesUrl: string;
        postUrl: string;
        readUrl: string;
        presenceUrl: string;
        sideNames: Record<string, string>;
        /** False where the host already names the panel (a tab labelled "Chat"). */
        showHeading?: boolean;
        /** Shown under the composer while the viewer can write. */
        composerHint?: string | null;
    }>(),
    { showHeading: true },
);

const page = usePage();
const viewerId = computed(() => String(page.props.auth?.user?.id ?? ''));

const snapshot = ref<Konventix.Community.Data.RoomSnapshotData | null>(null);
const failed = ref(false);
const gone = ref(false);
const reporting = ref<WallLine | null>(null);

/** The heartbeat says this person may no longer read the room (A5). */
function onGone(): void {
    snapshot.value = null;
    gone.value = true;
}

onMounted(async () => {
    try {
        // A same-origin route the server put in the slot's props.
        // gitlab-advanced-sast-exclude
        const response = await fetch(props.messagesUrl, roomRequest('get'));

        if (response.ok) {
            snapshot.value =
                (await response.json()) as Konventix.Community.Data.RoomSnapshotData;
        } else {
            failed.value = true;
        }
    } catch {
        failed.value = true;
    }
});
</script>

<template>
    <section
        id="chat"
        class="flex h-[min(36rem,80dvh)] flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        :aria-labelledby="props.showHeading ? 'chat-heading' : undefined"
        :aria-label="props.showHeading ? undefined : $t('Chat')"
    >
        <h2
            v-if="props.showHeading"
            id="chat-heading"
            class="text-base font-medium text-text"
        >
            {{ $t('Chat') }}
        </h2>
        <RoomWall
            v-if="snapshot"
            class="min-h-0 flex-1"
            :wall="snapshot"
            :endpoints="{
                messages: props.messagesUrl,
                post: props.postUrl,
                read: props.readUrl,
            }"
            :viewer-id="viewerId"
            :side-names="props.sideNames"
            reportable
            :read-only="snapshot.readOnlyReason === 'read_only'"
            :composer-hint="props.composerHint ?? null"
            :presence-url="props.presenceUrl"
            @report="reporting = $event"
            @gone="onGone"
        />
        <p v-else-if="gone" class="text-sm text-text-muted" role="status">
            {{ $t('You can no longer read this chat.') }}
        </p>
        <p v-else-if="failed" class="text-sm text-text-muted" role="status">
            {{ $t('The chat could not be loaded.') }}
        </p>
        <p v-else class="text-sm text-text-muted">
            {{ $t('Loading the chat …') }}
        </p>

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
    </section>
</template>

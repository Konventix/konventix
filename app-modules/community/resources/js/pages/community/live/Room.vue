<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import RoomController from '@/actions/Konventix/Community/Http/Controllers/RoomController';
import ReportController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReportController';
import Heading from '@/components/Heading.vue';
import ReportDialog from '@/components/interactions/ReportDialog.vue';
import { Badge } from '@/components/ui/badge';
import { hub } from '@/routes/platform';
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

const { presence } = useRoomPresence(props.room.presence, {
    beat: RoomController.presence().url,
    leave: RoomController.leave().url,
});

const reporting = ref<WallLine | null>(null);

function statusLabel(
    status: Konventix.Community.Enums.ConnectionStatus,
): string {
    switch (status) {
        case 'online':
            return trans('Online');
        case 'away':
            return trans('Away');
        case 'offline':
            return trans('Offline');
    }
}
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

            <aside
                class="flex flex-col gap-3"
                aria-labelledby="presence-heading"
            >
                <h2
                    id="presence-heading"
                    class="text-base font-medium text-text"
                >
                    {{ $t("Who's here") }}
                </h2>
                <p v-if="presence.length === 0" class="text-sm text-text-muted">
                    {{ $t('Nobody right now.') }}
                </p>
                <ul v-else class="flex flex-col gap-2">
                    <li
                        v-for="(person, index) in presence"
                        :key="index"
                        class="flex items-center gap-2 text-sm text-text"
                    >
                        <!-- Only people in this room are listed (ADR-0064,
                             WallReader::presence()), and a row carries no
                             account id: it is keyed by position, which is
                             all a display-only list needs. -->
                        <span
                            v-if="person.status !== 'offline'"
                            class="inline-block size-2 shrink-0 rounded-full"
                            :class="
                                person.status === 'online'
                                    ? 'bg-success'
                                    : 'bg-warning'
                            "
                            aria-hidden="true"
                        />
                        <span class="truncate">
                            {{ person.displayName ?? $t('Unknown') }}
                        </span>
                        <span class="sr-only"
                            >({{ statusLabel(person.status) }})</span
                        >
                        <Badge
                            v-if="person.checkedIn"
                            variant="secondary"
                            class="ml-auto"
                        >
                            {{ $t('Checked in') }}
                        </Badge>
                    </li>
                </ul>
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

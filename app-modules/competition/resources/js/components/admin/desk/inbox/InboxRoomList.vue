<script setup lang="ts">
import { formatDateTime } from '@/lib/datetime';
import { consoleStatusLabel, matchStateLabel } from '../../../public/labels';
import { matchLabel } from '../matchLabel';
import type { InboxRoom } from './inboxFilter';

/**
 * The inbox's list (spec A7.2): round, side names, state badge, last line
 * and unread per room; "Waiting for the desk" and a waiting game-server
 * result stand out. Each row is a button that opens the room in the panel.
 */
const props = defineProps<{ rooms: InboxRoom[]; selected: string | null }>();
const emit = defineEmits<{ select: [room: InboxRoom] }>();

function key(room: InboxRoom): string {
    return `${room.kind}:${room.subjectId}`;
}

function title(room: InboxRoom): string {
    return room.kind === 'competition'
        ? ''
        : matchLabel({
              bracket: room.bracket,
              round: room.round ?? 0,
              position: room.position ?? 0,
          });
}
</script>

<template>
    <ul class="flex flex-col gap-1">
        <li v-for="room in props.rooms" :key="key(room)">
            <button
                type="button"
                class="flex w-full flex-col items-start gap-1 rounded-md border border-border px-3 py-2 text-left text-sm hover:bg-subtle focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                :class="
                    props.selected === key(room) ? 'bg-subtle' : 'bg-surface'
                "
                :aria-current="
                    props.selected === key(room) ? 'true' : undefined
                "
                @click="emit('select', room)"
            >
                <span class="flex w-full items-center gap-2">
                    <span class="font-medium text-text">
                        {{
                            room.kind === 'competition'
                                ? $t('Competition room')
                                : title(room)
                        }}
                    </span>
                    <span
                        class="rounded bg-subtle px-1.5 text-xs text-text-muted"
                    >
                        {{
                            room.kind === 'competition'
                                ? consoleStatusLabel(room.state)
                                : matchStateLabel(room.state)
                        }}
                    </span>
                    <span
                        v-if="room.unread > 0"
                        class="ml-auto rounded-full bg-accent px-2 text-xs text-on-accent"
                    >
                        <span aria-hidden="true">{{ room.unread }}</span>
                        <span class="sr-only">{{
                            $t(':count unread', { count: String(room.unread) })
                        }}</span>
                    </span>
                </span>
                <span
                    v-if="room.sideNames.length > 0"
                    class="text-text-muted"
                    >{{ room.sideNames.join(` ${$t('vs')} `) }}</span
                >
                <span v-if="room.preview" class="line-clamp-1 text-text">{{
                    room.preview
                }}</span>
                <span v-if="room.lastLineAt" class="text-xs text-text-muted">{{
                    formatDateTime(room.lastLineAt)
                }}</span>
                <span
                    v-if="room.waitingForDesk"
                    class="text-xs font-medium text-warning"
                    >{{ $t('Waiting for the desk') }}</span
                >
                <span
                    v-if="room.serverResult"
                    class="text-xs font-medium text-warning"
                    >{{ $t('Game server result waiting for the desk') }}</span
                >
            </button>
        </li>
    </ul>
</template>

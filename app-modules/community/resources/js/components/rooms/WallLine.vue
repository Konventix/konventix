<script setup lang="ts">
import { Gamepad2, Info } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { formatTime } from '@/lib/datetime';
import { handleLabel } from './handle';
import { systemLineText } from './systemLines';
import type { WallEntry } from './wall';
import { isTombstone } from './wall';

/**
 * One line of a room as participants see it (spec A6). Web lines as before,
 * with a role chip in competition and match rooms (`A`, `B`, and the desk's "Tournament desk" badge); game
 * lines with a controller icon, the player's handle when the account is
 * linked and otherwise the in-game name in italics with "(in game)"; system
 * lines centred and muted, worded on the client from the timeline's
 * catalogue (`systemLines.ts`) — the server sends a kind and params, never
 * a sentence. Icons are decorative; their meaning is in an `sr-only` text.
 * A removed line is the tombstone, with neither body nor author (spec §4.2).
 * The `actions` slot is the report button; the hub card has none.
 *
 * A person is `@handle` (ADR-0065, D-CMM-09): a participant's line carries no
 * real name. The console's desk inbox gets `authorDisplayName` beside the
 * handle (ADR-0029) and shows it there.
 */
const props = withDefaults(
    defineProps<{ entry: WallEntry; sideNames?: Record<string, string> }>(),
    { sideNames: () => ({}) },
);

const line = computed(() => (isTombstone(props.entry) ? null : props.entry));
const source = computed(() => line.value?.source ?? 'web');

const systemText = computed(() =>
    line.value !== null && source.value === 'system'
        ? systemLineText(
              line.value.systemKind ?? '',
              line.value.params ?? {},
              props.sideNames,
          )
        : '',
);

/** A game line from a player without a linked account: the in-game name. */
const inGameName = computed(() =>
    line.value !== null &&
    source.value === 'game' &&
    line.value.authorUserId === null
        ? (line.value.authorLabel ?? trans('Unknown'))
        : null,
);

/** The handle, or on the desk the real name; "Participant" for nobody known. */
const authorName = computed(() =>
    line.value === null
        ? ''
        : (line.value.authorDisplayName ??
          handleLabel(line.value.authorUsername)),
);

function sideLabel(position: string): string {
    return props.sideNames[position] ?? trans('Side :side', { side: position });
}

const role = computed((): { chip: string; label: string } | null => {
    switch (line.value?.authorRole) {
        case 'side_a':
            return { chip: 'A', label: sideLabel('1') };
        case 'side_b':
            return { chip: 'B', label: sideLabel('2') };
        case 'staff':
            // The desk's badge (spec A7.2): "Turnierleitung" in every
            // competition and match room, never the generic "Staff".
            return {
                chip: trans('Tournament desk'),
                label: trans('Tournament desk'),
            };
        default:
            return null;
    }
});
</script>

<template>
    <li class="flex flex-col gap-0.5">
        <p v-if="line === null" class="text-sm text-text-muted italic">
            {{ $t('Removed by the organisers') }}
        </p>
        <p
            v-else-if="source === 'system'"
            class="flex items-center justify-center gap-1.5 text-center text-xs text-text-muted"
        >
            <Info class="size-3.5 shrink-0" aria-hidden="true" />
            <span class="sr-only">{{ $t('Match update:') }}</span>
            <span>{{ systemText }}</span>
            <time :datetime="line.postedAt" class="shrink-0">
                {{ formatTime(line.postedAt) }}
            </time>
        </p>
        <template v-else>
            <div class="flex items-baseline gap-2">
                <template v-if="source === 'game'">
                    <Gamepad2
                        class="size-3.5 shrink-0 self-center text-text-muted"
                        aria-hidden="true"
                    />
                    <span class="sr-only">{{ $t('Said in the game:') }}</span>
                </template>
                <span
                    v-if="inGameName !== null"
                    class="text-sm text-text italic"
                >
                    {{ $t(':name (in game)', { name: inGameName }) }}
                </span>
                <span v-else class="text-sm font-medium text-text">
                    {{ authorName }}
                </span>
                <Badge
                    v-if="role"
                    variant="outline"
                    class="px-1.5 py-0 text-xs"
                    :title="role.label"
                >
                    <span aria-hidden="true">{{ role.chip }}</span>
                    <span class="sr-only">{{ role.label }}</span>
                </Badge>
                <time :datetime="line.postedAt" class="text-xs text-text-muted">
                    {{ formatTime(line.postedAt) }}
                </time>
                <slot name="actions" />
            </div>
            <p class="text-sm break-words whitespace-pre-wrap text-text">
                {{ line.body }}
            </p>
        </template>
    </li>
</template>

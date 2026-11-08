<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';

/**
 * A server's current status (#760, D-GOP-24) as one badge: "Online 7/10",
 * "Offline" or "Unknown" (not polled, or the last answer is too old). The
 * latency is in the title text, the player count in the badge. Counts only:
 * there is no player list to show.
 */
type Status = Konventix.GameOps.Data.ServerStatusData;

const props = defineProps<{ status: Status | null }>();

const label = computed(() => {
    if (props.status === null) {
        return trans('Unknown');
    }

    if (!props.status.online) {
        return trans('Offline');
    }

    if (props.status.players === null) {
        return trans('Online');
    }

    return trans('Online :players/:max', {
        players: String(props.status.players),
        max: String(props.status.maxPlayers ?? '?'),
    });
});

const detail = computed(() => {
    const parts: string[] = [];

    if (props.status?.online) {
        if (props.status.map) {
            parts.push(props.status.map);
        }

        if (props.status.latencyMs !== null) {
            parts.push(`${props.status.latencyMs} ms`);
        }
    }

    return parts.join(' · ');
});
</script>

<template>
    <Badge
        :variant="
            status === null
                ? 'outline'
                : status.online
                  ? 'default'
                  : 'destructive'
        "
        :title="detail || undefined"
        data-test="server-status"
    >
        {{ label }}
    </Badge>
</template>

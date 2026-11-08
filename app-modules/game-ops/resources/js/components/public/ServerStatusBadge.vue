<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';

/**
 * One server's last probe as a short line: "Unknown" until a probe has
 * answered, then offline, or online with the player count (D-GOP-24).
 */
const props = defineProps<{
    status: Konventix.GameOps.Data.ServerStatusData | null;
}>();

const label = computed(() => {
    if (props.status === null) {
        return trans('Unknown');
    }

    if (!props.status.online) {
        return trans('Offline');
    }

    return props.status.players !== null && props.status.maxPlayers !== null
        ? trans('Online, :players of :max players', {
              players: String(props.status.players),
              max: String(props.status.maxPlayers),
          })
        : trans('Online');
});
</script>

<template>
    <span
        class="text-sm"
        :class="
            status?.online === true
                ? 'text-success'
                : status === null
                  ? 'text-text-muted'
                  : 'text-danger'
        "
        data-test="server-status"
        >{{ label }}</span
    >
</template>

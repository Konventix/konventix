<script setup lang="ts">
import { formatDateTime } from '@/lib/datetime';

/**
 * Which build the console runs (D-PLT-16, D-PLT-18): the exact version, the
 * short commit and the build date, in the sidebar's footer where an operator
 * looks when a report has to name the build it came from.
 *
 * The server shares this only with a signed-in console user (`admin.instance`
 * is null for anyone else), and brand-facing pages never receive more than
 * Major.Minor, so there is no visibility rule here: whatever arrives is shown.
 * Collapsed to icons the sidebar has no room for text, so the block steps
 * aside rather than showing a clipped string. On a phone it sits in the user
 * menu instead (`inMenu`), on the menu's surface rather than the sidebar's.
 */
defineProps<{
    instance: Konventix.Platform.Data.InstanceVersionData;
    inMenu?: boolean;
}>();
</script>

<template>
    <div
        class="px-2 text-xs leading-snug"
        :class="
            inMenu
                ? 'py-1.5 text-text-muted'
                : 'text-sidebar-foreground/60 group-data-[collapsible=icon]:hidden'
        "
        data-test="admin-instance-version"
    >
        <p class="truncate font-medium">
            {{ $t('Version :version', { version: instance.version }) }}
        </p>
        <p
            v-if="instance.shortCommit"
            class="truncate tabular-nums"
            :title="instance.commit ?? undefined"
        >
            {{ $t('Commit :commit', { commit: instance.shortCommit }) }}
        </p>
        <p v-if="instance.builtAt" class="truncate">
            {{ $t('Built :date', { date: formatDateTime(instance.builtAt) }) }}
        </p>
    </div>
</template>

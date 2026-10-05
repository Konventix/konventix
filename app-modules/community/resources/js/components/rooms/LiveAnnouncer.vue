<script setup lang="ts">
/**
 * The one polite live region for a wall (#324): it announces only what
 * arrived live — a line from somebody else over the socket, a lock, a mute —
 * and never the batch of lines a page opens with or a reconnect catches up.
 * The list itself carries no `aria-live`, because a live region re-reads
 * every added node and "Load older messages" adds fifty at once.
 *
 * The composable keeps only the last few messages and gives each an id, so
 * a burst is read as a few short items and an item is never re-announced
 * just because the window slid.
 */
defineProps<{ messages: Array<{ id: number; text: string }> }>();
</script>

<template>
    <div
        class="sr-only"
        role="log"
        aria-live="polite"
        aria-relevant="additions"
    >
        <p v-for="message in messages" :key="message.id">{{ message.text }}</p>
    </div>
</template>

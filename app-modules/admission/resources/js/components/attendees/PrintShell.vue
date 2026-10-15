<script setup lang="ts">
/**
 * The bare shell of the attendee print view (#103): no sidebar, no topbar,
 * just the page, so what leaves the printer is the list. A page names it
 * with `defineOptions({ layout: PrintShell })`, which the default console
 * layout yields to.
 */
</script>

<template>
    <div class="min-h-screen bg-background p-6 text-text print:p-0">
        <slot />
    </div>
</template>

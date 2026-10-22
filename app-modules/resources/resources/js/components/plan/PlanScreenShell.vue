<script setup lang="ts">
/**
 * The bare shell of the organiser's beamer and print view (D-RES-04,
 * D-RES-06): no sidebar, no topbar, just the page — what is on the projector
 * or leaves the printer is the plan. A page names it with
 * `defineOptions({ layout: PlanScreenShell })`, which the default console
 * layout yields to (the attendee print view, #103, does the same). The page
 * keeps its own landmark: the shell adds a `<main>` so a screen reader has
 * one, and the toolbar is the first thing in it.
 */
</script>

<template>
    <main
        id="main-content"
        class="min-h-screen bg-background text-text print:min-h-0"
    >
        <slot />
    </main>
</template>

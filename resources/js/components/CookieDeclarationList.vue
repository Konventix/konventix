<script setup lang="ts">
/**
 * One list of declared cookies, shared by the cookie-settings dialog and the
 * privacy page so the two can never describe the same cookie differently (#11).
 */
defineProps<{
    cookies: Array<{ name: string; purpose: string; lifetime: string }>;
}>();
</script>

<template>
    <ul class="flex flex-col gap-1 text-sm">
        <li v-for="cookie in cookies" :key="cookie.name">
            <code class="rounded-controls-xs bg-subtle px-1 text-xs">{{
                cookie.name
            }}</code>
            — {{ cookie.purpose }}
            <span class="text-text-muted">({{ cookie.lifetime }})</span>
        </li>
    </ul>
</template>

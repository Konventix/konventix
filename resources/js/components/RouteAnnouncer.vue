<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';
import { isNewPage } from '@/lib/focusOnNavigate';

/**
 * Inertia's head manager writes `<title>` through a 1 ms debounce, i.e. in a
 * timeout after Vue rendered the new page's `<Head>`. Reading the title in
 * `nextTick` would announce the previous page, so wait a macrotask with margin.
 */
const TITLE_SETTLE_DELAY_MS = 50;

const message = ref('');
let previousUrl: string | null = null;
let off: (() => void) | undefined;
let pending: ReturnType<typeof setTimeout> | undefined;

onMounted(() => {
    off = router.on('navigate', (event) => {
        const url = event.detail.page.url;
        const isNew = isNewPage(previousUrl, url);
        previousUrl = url;

        if (isNew) {
            clearTimeout(pending);
            pending = setTimeout(() => {
                message.value = document.title;
            }, TITLE_SETTLE_DELAY_MS);
        }
    });
});

onUnmounted(() => {
    off?.();
    clearTimeout(pending);
});
</script>

<template>
    <div class="sr-only" aria-live="polite" aria-atomic="true">
        {{ message }}
    </div>
</template>

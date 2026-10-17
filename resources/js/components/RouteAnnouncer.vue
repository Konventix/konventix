<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { nextTick, onMounted, onUnmounted, ref } from 'vue';
import { isNewPage } from '@/lib/focusOnNavigate';

const message = ref('');
let previousUrl: string | null = null;
let off: (() => void) | undefined;

onMounted(() => {
    off = router.on('navigate', (event) => {
        const url = event.detail.page.url;
        const isNew = isNewPage(previousUrl, url);
        previousUrl = url;

        if (isNew) {
            // The title is set by Inertia's head manager after the swap.
            void nextTick(() => (message.value = document.title));
        }
    });
});

onUnmounted(() => off?.());
</script>

<template>
    <div class="sr-only" aria-live="polite" aria-atomic="true">
        {{ message }}
    </div>
</template>

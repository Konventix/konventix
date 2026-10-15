<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';

defineProps<{ visible: boolean; href: string }>();
</script>

<template>
    <p
        v-if="visible"
        class="rounded-controls edge-controls border-border bg-subtle px-3 py-2 text-sm text-text"
    >
        {{ trans('Have you already looked in the help?') }}
        <a
            :href="href"
            target="_blank"
            rel="noopener"
            class="font-medium underline"
            >{{ trans('Open the help') }}</a
        >
    </p>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import { linkify } from '@/lib/interactions/linkify';

/**
 * A comment body as plain text with safe links (D-INT-03): text nodes only,
 * never HTML.
 */
const props = defineProps<{ body: string }>();

const segments = computed(() => linkify(props.body));
</script>

<template>
    <p class="text-sm break-words whitespace-pre-line text-text">
        <template v-for="(segment, index) in segments" :key="index">
            <a
                v-if="segment.kind === 'link'"
                :href="segment.href"
                rel="nofollow ugc noopener noreferrer"
                target="_blank"
                class="underline"
                >{{ segment.text }}</a
            >
            <template v-else>{{ segment.text }}</template>
        </template>
    </p>
</template>

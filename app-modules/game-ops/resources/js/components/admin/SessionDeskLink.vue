<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/** #818: from a GameOps session to its match on the tournament desk; nothing without a desk. */
defineProps<{ url: string | null }>();
</script>

<template>
    <Link
        v-if="url"
        :href="url"
        class="text-sm font-medium text-accent underline underline-offset-4"
        data-test="session-desk-link"
    >
        {{ $t('Open the match on the desk') }}
    </Link>
</template>

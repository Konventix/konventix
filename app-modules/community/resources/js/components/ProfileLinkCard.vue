<script setup lang="ts">
import { Eye } from '@lucide/vue';

/**
 * The settings page's window onto the public profile (#110): a link to
 * "my profile as others see it", or — when a moderator blocked it — the
 * notice with the reason. Contributed through the `settings.profile` slot.
 */
defineProps<{
    profileUrl: string | null;
    hidden: boolean;
    hiddenReason: string | null;
}>();
</script>

<template>
    <p
        v-if="hidden"
        class="rounded-controls edge-controls border-danger bg-surface px-3 py-2 text-sm text-text"
        role="status"
    >
        <strong>{{ $t('Your profile is blocked by moderation') }}</strong>
        <template v-if="hiddenReason"> — {{ hiddenReason }} </template>
    </p>
    <a
        v-else-if="profileUrl"
        :href="profileUrl"
        class="inline-flex items-center gap-2 text-sm text-accent hover:underline"
    >
        <Eye class="size-4" aria-hidden="true" />
        {{ $t('View your profile as others see it') }}
    </a>
</template>

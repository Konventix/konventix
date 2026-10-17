<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/**
 * The recipient cell of the delivery log's detail (#486): the person when
 * the account resolves within the viewer's reach, otherwise the bare record,
 * so a message to a deleted or out-of-reach account can still be traced by
 * its account id.
 */
defineProps<{
    recipientName: string | null;
    recipientUsername: string | null;
    recipientUrl: string | null;
    recipientEmail: string;
    recipientId: string | null;
}>();
</script>

<template>
    <div>
        <template v-if="recipientName">
            <Link
                v-if="recipientUrl"
                :href="recipientUrl"
                class="underline-offset-2 hover:underline"
            >
                {{ recipientName }}
            </Link>
            <template v-else>{{ recipientName }}</template>
            <span v-if="recipientUsername" class="text-text-muted">
                @{{ recipientUsername }}
            </span>
        </template>
        <span
            :class="recipientName ? 'block text-xs text-text-muted' : ''"
            data-testid="recipient-email"
        >
            {{ recipientEmail }}
        </span>
        <span
            v-if="!recipientName && recipientId"
            class="block font-mono text-xs text-text-muted"
            data-testid="recipient-id"
        >
            {{ recipientId }}
        </span>
    </div>
</template>

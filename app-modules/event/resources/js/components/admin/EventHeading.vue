<script setup lang="ts">
import { formatEventRange } from '@/lib/datetime';
import { eventStateLabel } from '../../lib/labels';
defineProps<{ event: Konventix.Event.Data.EventHeaderData }>();

const stateBadgeClass: Record<string, string> = {
    draft: 'bg-surface-muted text-text-muted',
    announced: 'bg-accent/15 text-accent',
    published: 'bg-success/15 text-success',
    running: 'bg-success/15 text-success',
    concluded: 'bg-surface-muted text-text-muted',
    archived: 'bg-surface-muted text-text-muted',
    cancelled: 'bg-danger/15 text-danger',
};
</script>

<template>
    <div class="flex min-w-0 flex-col gap-1">
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-semibold break-words text-text">
                {{ event.name }}
            </h1>
            <span
                class="rounded px-1.5 py-0.5 text-xs"
                :class="
                    stateBadgeClass[event.state] ??
                    'bg-surface-muted text-text-muted'
                "
            >
                {{ eventStateLabel(event.state) }}
            </span>
        </div>
        <p class="text-sm text-text-muted">
            {{ formatEventRange(event.startsAt, event.endsAt, event.timezone) }}
        </p>
    </div>
</template>

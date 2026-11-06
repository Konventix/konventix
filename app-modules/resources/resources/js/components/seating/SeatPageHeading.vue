<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { show as showEvent } from '@/routes/event';

/**
 * The heading of the registrant's seat pages (`seating/Pick`,
 * `seating/RowSwitch`): the page title, followed by the event's name, linked
 * to its landing page when a slug is known. Display only.
 */
defineProps<{
    title: string;
    eventName: string | null;
    eventSlug: string | null;
}>();
</script>

<template>
    <h1 class="text-xl font-semibold tracking-tight">
        {{ title
        }}<template v-if="eventName">
            —
            <Link
                v-if="eventSlug"
                :href="showEvent(eventSlug).url"
                class="underline-offset-4 hover:underline"
            >
                {{ eventName }}
            </Link>
            <template v-else>{{ eventName }}</template>
        </template>
    </h1>
</template>

<script setup lang="ts">
import { Printer } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { a6 as printA6 } from '@/routes/admin/events/attendees';
import AttendeeLabelButtons from './AttendeeLabelButtons.vue';

/**
 * The A6 batch print of the attendee list (#759, D-BDG-15): the tickets still
 * lacking a badge whose rules give the batch route, or everything the list
 * shows with its search and filters. Both open the PDF in a new tab, ready for
 * a duplex printer. The label batch (#801) sits beside them.
 */
const props = defineProps<{
    eventId: string;
    /** The list's search and filters, as the print view takes them. */
    query: Record<string, string>;
}>();

const pendingUrl = computed(
    () => printA6(props.eventId, { query: { scope: 'pending' } }).url,
);
const listedUrl = computed(
    () =>
        printA6(props.eventId, { query: { ...props.query, scope: 'listed' } })
            .url,
);
</script>

<template>
    <Button as-child variant="outline" size="sm">
        <a
            :href="pendingUrl"
            target="_blank"
            rel="noopener"
            data-test="attendees-a6-pending"
        >
            <Printer class="size-4" />
            {{ $t('Print missing A6 badges') }}
        </a>
    </Button>
    <Button as-child variant="outline" size="sm">
        <a
            :href="listedUrl"
            target="_blank"
            rel="noopener"
            data-test="attendees-a6-listed"
        >
            <Printer class="size-4" />
            {{ $t('Print A6 badges for this list') }}
        </a>
    </Button>
    <AttendeeLabelButtons :event-id="eventId" :query="query" />
</template>

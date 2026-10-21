<script setup lang="ts">
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { formatDateTime, toLocalDateTimeInput } from '@/lib/datetime';
import { offerSignupClose } from './signupCloseSuggestion';

/**
 * The line under "Signup closes" that offers the event's start (D-CMP-42).
 * Pre-signup is a binding entry, so a close that is left empty means entries
 * keep coming until somebody closes signup by hand; the usual close is the
 * moment the doors open. A button, not a silent default: the organizer sees
 * what is proposed and takes it or types another moment.
 *
 * `eventStart` is the event's start as an ISO-8601 instant (null when the
 * console has not heard of one); `current` is the field's wall clock.
 */
const props = defineProps<{
    eventStart: string | null;
    current: string;
}>();

const emit = defineEmits<{
    use: [value: string];
}>();

const suggestion = computed(() =>
    props.eventStart === null ? null : toLocalDateTimeInput(props.eventStart),
);

const offered = computed(() =>
    offerSignupClose(props.current, suggestion.value),
);
</script>

<template>
    <p
        v-if="offered && eventStart !== null && suggestion !== null"
        class="flex flex-wrap items-center gap-2 text-xs text-text-muted"
        data-test="signup-close-suggestion"
    >
        <span>{{
            $t(
                'The event starts on :when. Closing signup then is the usual choice.',
                { when: formatDateTime(eventStart) },
            )
        }}</span>
        <Button
            type="button"
            variant="outline"
            size="sm"
            @click="emit('use', suggestion)"
        >
            {{ $t('Use the event start') }}
        </Button>
    </p>
</template>

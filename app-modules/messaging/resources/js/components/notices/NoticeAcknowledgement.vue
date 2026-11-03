<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { CheckCheck } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';

/**
 * "I've got it" for one notice (#649 AP3, D-NTF-04), wherever a recipient
 * meets it: an inbox row, the notice timeline, the page behind the mail's
 * signed link. Once somebody acknowledged it, every reader sees who and when
 * instead of the button; a reader who cannot see the subject any more gets
 * neither. `url` is the endpoint the button posts to — each place has its own
 * (the inbox row, the notice, the signed twin of the mail link), and the
 * server builds or names it.
 */
const props = defineProps<{
    state: Konventix.Messaging.Data.NoticeStateData;
    url: string;
}>();

const sending = ref(false);

function acknowledge(): void {
    router.post(
        props.url,
        {},
        {
            preserveScroll: true,
            onStart: () => (sending.value = true),
            onFinish: () => (sending.value = false),
        },
    );
}
</script>

<template>
    <p
        v-if="props.state.acknowledgedAt"
        class="flex items-center gap-1.5 text-sm text-text-muted"
        role="status"
    >
        <CheckCheck class="size-4 text-success" aria-hidden="true" />
        <span>
            {{
                $t('Acknowledged by :name at :time', {
                    name: props.state.acknowledgedBy ?? $t('Deleted account'),
                    time: formatDateTime(props.state.acknowledgedAt),
                })
            }}
        </span>
    </p>
    <Button
        v-else-if="props.state.canAcknowledge"
        type="button"
        size="sm"
        :disabled="sending"
        @click="acknowledge"
    >
        <CheckCheck class="size-4" aria-hidden="true" />
        {{ $t('Acknowledge') }}
    </Button>
</template>

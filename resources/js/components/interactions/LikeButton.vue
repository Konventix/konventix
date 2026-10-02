<script setup lang="ts">
import { Heart } from '@lucide/vue';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { settled, toggled } from '@/lib/interactions/likes';
import type { LikeState } from '@/lib/interactions/likes';
import { sendJson } from '@/lib/interactions/request';

/**
 * A like (D-INT-04): optimistic, then the server's count. Not signed in or
 * not allowed renders the count alone — never a button that cannot work.
 */
const props = defineProps<{
    url: { store: string; destroy: string };
    count: number;
    reacted: boolean;
    canReact: boolean;
    /** What is being liked, for the accessible name ("Like image 12"). */
    label: string;
}>();

const emit = defineEmits<{ changed: [state: LikeState] }>();

const state = ref<LikeState>({ count: props.count, reacted: props.reacted });
const busy = ref(false);

watch(
    () => [props.count, props.reacted] as const,
    ([count, reacted]) => {
        state.value = { count, reacted };
    },
);

async function toggle(): Promise<void> {
    if (busy.value) {
        return;
    }

    const previous = state.value;
    state.value = toggled(previous);
    busy.value = true;

    const answer = await sendJson<LikeState>(
        previous.reacted ? props.url.destroy : props.url.store,
        previous.reacted ? 'delete' : 'post',
    );

    state.value = settled(previous, answer.ok ? answer.data : null);
    busy.value = false;

    if (answer.ok) {
        emit('changed', state.value);
    } else {
        toast.error(answer.message);
    }
}
</script>

<template>
    <button
        v-if="canReact"
        type="button"
        class="inline-flex items-center gap-1 rounded-controls px-2 py-1 text-sm text-text-muted hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        :aria-pressed="state.reacted ? 'true' : 'false'"
        :aria-label="
            state.reacted
                ? $t('Unlike :what', { what: label })
                : $t('Like :what', { what: label })
        "
        :disabled="busy"
        @click="toggle"
    >
        <Heart
            class="size-4"
            :class="state.reacted ? 'fill-danger text-danger' : ''"
            aria-hidden="true"
        />
        <span>{{ state.count }}</span>
    </button>
    <span
        v-else
        class="inline-flex items-center gap-1 px-2 py-1 text-sm text-text-muted"
    >
        <Heart class="size-4" aria-hidden="true" />
        <span>{{ state.count }}</span>
        <span class="sr-only">{{ $t('likes') }}</span>
    </span>
</template>

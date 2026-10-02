<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { Button } from '@/components/ui/button';
import { useFormField } from '@/composables/useFormField';
import { sendJson } from '@/lib/interactions/request';

/**
 * Writes one comment or reply (D-INT-03): plain text, at most 2000
 * characters. The text stays on failure so nothing typed is lost.
 */
type Comment = Konventix.Platform.Data.Interactions.CommentData;

const MAX_LENGTH = 2000;

const props = defineProps<{
    submitUrl: string;
    placeholder: string;
    autofocus?: boolean;
}>();

const emit = defineEmits<{ posted: [comment: Comment]; cancel: [] }>();

const field = useFormField('body', { scope: useId(), hint: true });
const body = ref('');
const error = ref<string | null>(null);
const sending = ref(false);

const remaining = computed(() => MAX_LENGTH - body.value.length);

async function submit(): Promise<void> {
    if (sending.value || body.value.trim() === '') {
        return;
    }

    sending.value = true;
    error.value = null;

    const answer = await sendJson<Comment>(props.submitUrl, 'post', {
        body: body.value,
    });

    sending.value = false;

    if (answer.ok) {
        body.value = '';
        emit('posted', answer.data);
    } else {
        error.value = answer.errors.body ?? answer.message;
    }
}
</script>

<template>
    <form class="flex flex-col gap-2" novalidate @submit.prevent="submit">
        <label :for="field.id" class="sr-only">{{ placeholder }}</label>
        <textarea
            v-bind="field.inputAttrs(error)"
            v-model="body"
            rows="3"
            :maxlength="MAX_LENGTH"
            :placeholder="placeholder"
            :autofocus="autofocus"
            :aria-describedby="field.describedBy(error)"
            class="w-full resize-y rounded-controls edge-controls border-border bg-surface px-3 py-2 text-sm text-text shadow-controls-flat focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
        />
        <p
            :id="field.hintId"
            class="text-xs text-text-muted"
            :role="remaining <= 100 ? 'status' : undefined"
        >
            {{ $t(':count characters left', { count: String(remaining) }) }}
        </p>
        <p v-if="error" :id="field.errorId" class="text-sm text-danger">
            {{ error }}
        </p>
        <div class="flex gap-2">
            <Button type="submit" :disabled="sending || body.trim() === ''">{{
                $t('Post')
            }}</Button>
            <Button type="button" variant="ghost" @click="emit('cancel')">{{
                $t('Cancel')
            }}</Button>
        </div>
    </form>
</template>

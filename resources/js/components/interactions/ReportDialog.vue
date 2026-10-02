<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { ref, useId, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { sendJson } from '@/lib/interactions/request';

/**
 * Reporting a gallery item or a comment (ADR-0076): one of five reasons and
 * an optional note. The reporter's identity never reaches whoever wrote the
 * content.
 */
type Reason = Konventix.Platform.Enums.ReportReason;

const props = defineProps<{
    open: boolean;
    url: string | null;
    excerpt: string | null;
}>();

const emit = defineEmits<{ close: [] }>();

const reasons: { value: Reason; label: string }[] = [
    { value: 'spam', label: trans('Spam') },
    { value: 'abuse', label: trans('Insult or harassment') },
    { value: 'personal_rights', label: trans('Violates my personal rights') },
    { value: 'illegal', label: trans('Illegal content') },
    { value: 'other', label: trans('Something else') },
];

const reason = ref<Reason | null>(null);
const note = ref('');
const error = ref<string | null>(null);
const sending = ref(false);
const groupId = useId();
const noteId = useId();
const errorId = useId();

watch(
    () => props.open,
    (open) => {
        if (open) {
            reason.value = null;
            note.value = '';
            error.value = null;
        }
    },
);

async function submit(): Promise<void> {
    if (props.url === null || reason.value === null || sending.value) {
        return;
    }

    sending.value = true;

    const answer = await sendJson<unknown>(props.url, 'post', {
        reason: reason.value,
        note: note.value === '' ? null : note.value,
    });

    sending.value = false;

    if (answer.ok) {
        toast.success(trans('Thanks. A moderator will look at it.'));
        emit('close');
    } else {
        error.value =
            answer.errors.reason ?? answer.errors.note ?? answer.message;
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => !value && emit('close')">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Report') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'A moderator sees this content and your note. Whoever wrote it will not learn that you reported it.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form
                class="flex flex-col gap-3"
                novalidate
                @submit.prevent="submit"
            >
                <blockquote
                    v-if="excerpt"
                    class="border-l-2 border-border pl-3 text-sm break-words text-text-muted"
                >
                    {{ excerpt }}
                </blockquote>
                <fieldset
                    class="flex flex-col gap-2"
                    :aria-describedby="error !== null ? errorId : undefined"
                >
                    <legend class="mb-1 text-sm font-medium text-text">
                        {{ $t('Why are you reporting this?') }}
                    </legend>
                    <label
                        v-for="option in reasons"
                        :key="option.value"
                        class="flex items-center gap-2 text-sm text-text"
                    >
                        <input
                            v-model="reason"
                            type="radio"
                            :name="groupId"
                            :value="option.value"
                            :aria-invalid="error !== null ? 'true' : undefined"
                        />
                        {{ option.label }}
                    </label>
                </fieldset>
                <div class="flex flex-col gap-1">
                    <label :for="noteId" class="text-sm font-medium text-text">
                        {{ $t('Your note (optional)') }}
                    </label>
                    <textarea
                        :id="noteId"
                        v-model="note"
                        rows="3"
                        maxlength="500"
                        :aria-describedby="error !== null ? errorId : undefined"
                        class="w-full resize-none rounded-controls edge-controls border-border bg-surface px-3 py-2 text-sm text-text shadow-controls-flat focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                    />
                </div>
                <p v-if="error" :id="errorId" class="text-sm text-danger">
                    {{ error }}
                </p>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="ghost"
                        @click="emit('close')"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="sending || reason === null"
                        >{{ $t('Report') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { RoomDeskActions } from './deskActions';
import { refusalOf, unreachable } from './deskActions';
import { roomRequest } from './request';

/**
 * Inline moderation of one line for the desk (spec A7.2, A7.3): remove it
 * with a reason, mute its author with a reason and a duration. Game lines
 * of unlinked players have no author to mute. Talks JSON to Community's
 * console routes; a refusal is shown under the form.
 */
const props = defineProps<{
    line: { id: string; authorUserId: string | null };
    /** Who wrote it, so the buttons say which line they act on. */
    authorName?: string | null;
    actions: RoomDeskActions;
}>();
const emit = defineEmits<{ changed: [] }>();

const who = computed(() => props.authorName ?? trans('Unknown'));

const open = ref<'remove' | 'mute' | null>(null);
const reason = ref('');
const minutes = ref<number | null>(15);
const error = ref<string | undefined>();
const sending = ref(false);

async function send(
    method: 'post' | 'delete',
    url: string,
    body: Record<string, unknown>,
): Promise<void> {
    error.value = undefined;
    sending.value = true;

    try {
        // A same-origin console route the page handed over; nothing typed
        // here steers it.
        // gitlab-advanced-sast-exclude
        const response = await fetch(url, roomRequest(method, body));

        if (!response.ok) {
            error.value = await refusalOf(response);

            return;
        }

        open.value = null;
        reason.value = '';
        emit('changed');
    } catch {
        error.value = unreachable();
    } finally {
        sending.value = false;
    }
}

function submit(): void {
    if (open.value === 'remove') {
        void send('delete', props.actions.remove(props.line.id), {
            reason: reason.value,
        });
    } else if (open.value === 'mute' && props.line.authorUserId !== null) {
        void send('post', props.actions.mute(props.line.authorUserId), {
            reason: reason.value,
            minutes: minutes.value,
        });
    }
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <div class="flex gap-2">
            <Button
                type="button"
                size="sm"
                variant="ghost"
                :aria-expanded="open === 'remove'"
                :aria-label="$t('Remove line by :name', { name: who })"
                @click="open = open === 'remove' ? null : 'remove'"
                >{{ $t('Remove line') }}</Button
            >
            <Button
                v-if="props.line.authorUserId !== null"
                type="button"
                size="sm"
                variant="ghost"
                :aria-expanded="open === 'mute'"
                :aria-label="$t('Mute :name', { name: who })"
                @click="open = open === 'mute' ? null : 'mute'"
                >{{ $t('Mute author') }}</Button
            >
        </div>
        <form
            v-if="open !== null"
            class="flex flex-wrap items-end gap-2"
            novalidate
            @submit.prevent="submit"
        >
            <div class="grid gap-1">
                <Label :for="`moderation-reason-${props.line.id}`">{{
                    $t('Reason')
                }}</Label>
                <Input
                    :id="`moderation-reason-${props.line.id}`"
                    v-model="reason"
                    required
                    maxlength="255"
                />
            </div>
            <div v-if="open === 'mute'" class="grid gap-1">
                <Label :for="`moderation-minutes-${props.line.id}`">{{
                    $t('Minutes')
                }}</Label>
                <Input
                    :id="`moderation-minutes-${props.line.id}`"
                    v-model.number="minutes"
                    type="number"
                    min="1"
                    max="10080"
                />
            </div>
            <Button size="sm" type="submit" :disabled="sending">{{
                open === 'remove' ? $t('Remove line') : $t('Mute author')
            }}</Button>
            <InputError :message="error" role="alert" />
        </form>
    </div>
</template>

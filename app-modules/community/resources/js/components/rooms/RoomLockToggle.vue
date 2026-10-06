<script setup lang="ts">
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import type { RoomDeskActions } from './deskActions';
import { refusalOf, unreachable } from './deskActions';
import { roomRequest } from './request';

/** Lock or unlock the open room from the desk (spec A7.2, D-COM-08): readable, not writable, reversible. */
const props = defineProps<{ locked: boolean; actions: RoomDeskActions }>();
const emit = defineEmits<{ changed: [] }>();
const error = ref<string | undefined>();
const sending = ref(false);

async function toggle(): Promise<void> {
    error.value = undefined;
    sending.value = true;

    try {
        // A same-origin console route the page handed over.
        // gitlab-advanced-sast-exclude
        const response = await fetch(
            props.locked ? props.actions.unlock : props.actions.lock,
            roomRequest(props.locked ? 'delete' : 'post'),
        );

        if (!response.ok) {
            error.value = await refusalOf(response);

            return;
        }

        emit('changed');
    } catch {
        error.value = unreachable();
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <div class="flex items-center gap-2">
        <Button
            type="button"
            size="sm"
            variant="outline"
            :disabled="sending"
            @click="toggle"
            >{{ props.locked ? $t('Unlock chat') : $t('Lock chat') }}</Button
        >
        <InputError :message="error" role="alert" />
    </div>
</template>

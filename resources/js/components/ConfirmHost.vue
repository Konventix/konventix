<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { confirmQueue } from '@/composables/useConfirm';
import type { ConfirmOptions } from '@/lib/confirmQueue';

const open = computed({
    get: () => confirmQueue.current.value !== null,
    set: (value: boolean) => {
        if (!value) {
            confirmQueue.settle(false);
        }
    },
});

/**
 * The queue empties the moment a question is answered, but the dialog
 * animates out for a moment after: render the last question asked, so the
 * title, body and buttons do not blank while it fades.
 */
const shown = ref<ConfirmOptions | null>(confirmQueue.current.value);

watch(
    () => confirmQueue.current.value,
    (options) => {
        if (options !== null) {
            shown.value = options;
        }
    },
);

function restoreFocus(event: Event): void {
    event.preventDefault();
    confirmQueue.restoreFocus();
}
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogContent @close-auto-focus="restoreFocus">
            <AlertDialogHeader>
                <AlertDialogTitle>{{ shown?.title }}</AlertDialogTitle>
                <AlertDialogDescription v-if="shown?.body">
                    {{ shown?.body }}
                </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
                <AlertDialogCancel>{{
                    shown?.cancelLabel ?? $t('Cancel')
                }}</AlertDialogCancel>
                <Button
                    :variant="shown?.destructive ? 'destructive' : 'default'"
                    @click="confirmQueue.settle(true)"
                >
                    {{ shown?.confirmLabel }}
                </Button>
            </AlertDialogFooter>
        </AlertDialogContent>
    </AlertDialog>
</template>

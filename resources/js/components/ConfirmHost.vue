<script setup lang="ts">
import { computed } from 'vue';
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

const open = computed({
    get: () => confirmQueue.current.value !== null,
    set: (value: boolean) => {
        if (!value) {
            confirmQueue.settle(false);
        }
    },
});

function restoreFocus(event: Event): void {
    event.preventDefault();
    confirmQueue.restoreFocus();
}
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogContent @close-auto-focus="restoreFocus">
            <AlertDialogHeader>
                <AlertDialogTitle>{{
                    confirmQueue.current.value?.title
                }}</AlertDialogTitle>
                <AlertDialogDescription v-if="confirmQueue.current.value?.body">
                    {{ confirmQueue.current.value?.body }}
                </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
                <AlertDialogCancel>{{
                    confirmQueue.current.value?.cancelLabel ?? $t('Cancel')
                }}</AlertDialogCancel>
                <Button
                    :variant="
                        confirmQueue.current.value?.destructive
                            ? 'destructive'
                            : 'default'
                    "
                    @click="confirmQueue.settle(true)"
                >
                    {{ confirmQueue.current.value?.confirmLabel }}
                </Button>
            </AlertDialogFooter>
        </AlertDialogContent>
    </AlertDialog>
</template>

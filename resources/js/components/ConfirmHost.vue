<script setup lang="ts">
import { computed } from 'vue';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { buttonVariants } from '@/components/ui/button';
import { confirmQueue } from '@/composables/useConfirm';

const open = computed({
    get: () => confirmQueue.current.value !== null,
    set: (value: boolean) => {
        if (!value) {
            confirmQueue.settle(false);
        }
    },
});
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogContent v-if="confirmQueue.current.value">
            <AlertDialogHeader>
                <AlertDialogTitle>{{ confirmQueue.current.value.title }}</AlertDialogTitle>
                <AlertDialogDescription v-if="confirmQueue.current.value.body">
                    {{ confirmQueue.current.value.body }}
                </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
                <AlertDialogCancel>{{ $t('Cancel') }}</AlertDialogCancel>
                <AlertDialogAction
                    :class="buttonVariants({ variant: confirmQueue.current.value.destructive ? 'destructive' : 'default' })"
                    @click="confirmQueue.settle(true)"
                >
                    {{ confirmQueue.current.value.confirmLabel }}
                </AlertDialogAction>
            </AlertDialogFooter>
        </AlertDialogContent>
    </AlertDialog>
</template>

<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * The roster's one confirmation (design §4.1): cancel a shift, release a
 * helper, give a shift back, decline a request. The caller words it — the
 * description names what happens to the crew badge. The dialog primitive
 * traps focus while open and hands it back to the pressed button on close.
 */
const open = defineModel<boolean>('open', { required: true });

defineProps<{
    title: string;
    description: string;
    confirmLabel: string;
    destructive?: boolean;
    /** People the action affects, listed under the description. */
    names?: string[];
}>();

const emit = defineEmits<{ confirm: [] }>();

function confirm(): void {
    emit('confirm');
    open.value = false;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent :show-close-button="false">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>
            <ul
                v-if="names && names.length > 0"
                class="list-inside list-disc text-sm"
            >
                <li v-for="(name, index) in names" :key="index">{{ name }}</li>
            </ul>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button type="button" variant="secondary">
                        {{ $t('Keep') }}
                    </Button>
                </DialogClose>
                <Button
                    type="button"
                    :variant="destructive === false ? 'default' : 'destructive'"
                    @click="confirm"
                >
                    {{ confirmLabel }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

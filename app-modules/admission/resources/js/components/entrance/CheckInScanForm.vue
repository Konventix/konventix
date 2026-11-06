<script setup lang="ts">
import { Camera } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * The scan box of the console check-in desk (D-ENT-08): a keyboard-wedge
 * scanner types the code and Enter submits. Display only: the page resolves
 * the code, owns the camera and the focus; its `fieldId` is what it focuses.
 */
defineProps<{ fieldId: string; resolving: boolean }>();

const emit = defineEmits<{ submit: []; openCamera: [] }>();

const value = defineModel<string>({ required: true });
</script>

<template>
    <form
        class="flex flex-wrap items-end gap-3"
        data-test="scan-form"
        @submit.prevent="emit('submit')"
    >
        <div class="grid min-w-0 grow basis-64 gap-2">
            <Label :for="fieldId">{{ $t('Scan a ticket') }}</Label>
            <Input
                :id="fieldId"
                v-model="value"
                autofocus
                autocomplete="off"
                autocapitalize="off"
                spellcheck="false"
                :placeholder="
                    $t('Scan the QR code, or type a ticket reference')
                "
            />
        </div>
        <Button type="submit" :disabled="resolving">
            {{ $t('Look up') }}
        </Button>
        <Button
            type="button"
            variant="outline"
            data-test="open-camera"
            @click="emit('openCamera')"
        >
            <Camera class="size-4" />
            {{ $t('Camera') }}
        </Button>
    </form>
</template>

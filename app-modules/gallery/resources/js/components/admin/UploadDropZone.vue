<script setup lang="ts">
import { ref } from 'vue';

/**
 * The bulk upload's target: a `<label>` around a real file input, so it is
 * reachable and operable with the keyboard, plus drag and drop for a mouse.
 * It only hands files up; what is accepted is `uploadQueue`'s decision.
 */
const emit = defineEmits<{ files: [files: File[]] }>();

const over = ref(false);
const input = ref<HTMLInputElement | null>(null);

function picked(): void {
    const list = Array.from(input.value?.files ?? []);

    if (list.length > 0) {
        emit('files', list);
    }

    // The same file may be chosen again after a failure.
    if (input.value) {
        input.value.value = '';
    }
}

function dropped(event: DragEvent): void {
    over.value = false;

    const list = Array.from(event.dataTransfer?.files ?? []);

    if (list.length > 0) {
        emit('files', list);
    }
}
</script>

<template>
    <label
        class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed border-border p-8 text-center text-sm text-text-muted focus-within:ring-2 focus-within:ring-ring hover:bg-surface-muted"
        :class="{ 'border-primary bg-surface-muted': over }"
        @dragenter.prevent="over = true"
        @dragover.prevent="over = true"
        @dragleave.prevent="over = false"
        @drop.prevent="dropped"
    >
        <span class="font-medium text-text">
            {{ $t('Drop photos here or choose files') }}
        </span>
        <span>{{ $t('JPEG, PNG or WebP, up to 30 MB each.') }}</span>
        <input
            ref="input"
            type="file"
            multiple
            accept="image/jpeg,image/png,image/webp"
            class="sr-only"
            @change="picked"
        />
    </label>
</template>

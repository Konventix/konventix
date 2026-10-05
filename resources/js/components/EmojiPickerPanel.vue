<script setup lang="ts">
import EmojiPicker from 'vue3-emoji-picker';
import 'vue3-emoji-picker/css';
import type { EmojiSelection } from '@/lib/statusEmoji';

defineProps<{ theme: 'light' | 'dark' }>();
const emit = defineEmits<{ select: [selection: EmojiSelection] }>();
</script>

<template>
    <EmojiPicker
        :native="true"
        :theme="theme"
        :disable-skin-tones="true"
        @select="(selection: EmojiSelection) => emit('select', selection)"
    />
</template>

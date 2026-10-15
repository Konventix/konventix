<script setup lang="ts">
import { ChevronDown, ChevronUp } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';

/**
 * Up and down for one row of an ordered list. Buttons, not a row click: the
 * row is structure and a `<tr>` cannot take focus (.ai/rules/js.md).
 */
defineProps<{
    name: string;
    first: boolean;
    last: boolean;
}>();

defineEmits<{
    (e: 'up'): void;
    (e: 'down'): void;
}>();
</script>

<template>
    <div class="flex items-center gap-1">
        <Button
            type="button"
            variant="ghost"
            size="icon-sm"
            :disabled="first"
            :aria-label="trans('Move :name up', { name })"
            @click="$emit('up')"
        >
            <ChevronUp class="size-4" />
        </Button>
        <Button
            type="button"
            variant="ghost"
            size="icon-sm"
            :disabled="last"
            :aria-label="trans('Move :name down', { name })"
            @click="$emit('down')"
        >
            <ChevronDown class="size-4" />
        </Button>
    </div>
</template>

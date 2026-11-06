<script setup lang="ts">
// "Search in": the picked event, the picked brand, or everything the person may
// see (D-SRC-08). A request to narrow; the server never widens from it. Hidden
// when there is only one choice.
import type { ScopeOption } from '@/composables/useSearchScopes';
import type { SearchScope } from '@/lib/consoleSearch';

defineProps<{
    options: ScopeOption[];
    modelValue: SearchScope;
}>();

defineEmits<{
    'update:modelValue': [scope: SearchScope];
}>();
</script>

<template>
    <div
        v-if="options.length > 1"
        class="inline-flex flex-wrap gap-0.5 rounded-md border border-border bg-background p-0.5"
        role="group"
        :aria-label="$t('Search in')"
    >
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            class="rounded px-2.5 py-1 text-xs transition-colors outline-none focus-visible:ring-2 focus-visible:ring-ring"
            :class="
                modelValue === option.value
                    ? 'bg-primary font-medium text-primary-foreground'
                    : 'text-text-muted hover:bg-subtle'
            "
            :aria-pressed="modelValue === option.value"
            :data-test="`scope-${option.value}`"
            @click="$emit('update:modelValue', option.value)"
        >
            {{ option.label }}
        </button>
    </div>
</template>

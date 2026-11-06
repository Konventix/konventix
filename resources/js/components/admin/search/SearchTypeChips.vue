<script setup lang="ts">
// The type filter of the console search (#677): one chip per kind of hit with its
// count, plus "All". Filters what is already loaded; nothing is fetched.
import type { SearchGroup } from '@/lib/consoleSearch';

defineProps<{
    groups: SearchGroup[];
    /** The chip that is on; null is "All". */
    modelValue: string | null;
}>();

defineEmits<{
    'update:modelValue': [type: string | null];
}>();

function countLabel(group: SearchGroup): string {
    return group.capped ? `${group.count}+` : String(group.count);
}
</script>

<template>
    <div
        v-if="groups.length > 1"
        class="flex flex-wrap gap-1.5"
        role="group"
        :aria-label="$t('Filter by type')"
    >
        <button
            type="button"
            class="rounded-full border px-2.5 py-0.5 text-xs transition-colors outline-none focus-visible:ring-2 focus-visible:ring-ring"
            :class="
                modelValue === null
                    ? 'border-primary bg-primary font-medium text-primary-foreground'
                    : 'border-border text-text-muted hover:bg-subtle'
            "
            :aria-pressed="modelValue === null"
            data-test="chip-all"
            @click="$emit('update:modelValue', null)"
        >
            {{ $t('All') }}
        </button>
        <button
            v-for="group in groups"
            :key="group.type"
            type="button"
            class="rounded-full border px-2.5 py-0.5 text-xs transition-colors outline-none focus-visible:ring-2 focus-visible:ring-ring"
            :class="
                modelValue === group.type
                    ? 'border-primary bg-primary font-medium text-primary-foreground'
                    : 'border-border text-text-muted hover:bg-subtle'
            "
            :aria-pressed="modelValue === group.type"
            :data-test="`chip-${group.type}`"
            @click="$emit('update:modelValue', group.type)"
        >
            {{ group.label }} {{ countLabel(group) }}
        </button>
    </div>
</template>

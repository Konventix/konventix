<script setup lang="ts">
/**
 * One sponsor in a console picker (Event › Sponsors, and the block editors):
 * small logo, name, an optional badge, and the row's own buttons in the
 * `actions` slot.
 */
type Option = Konventix.Sponsoring.Data.SponsorOptionData;

defineProps<{
    option: Option;
    /** Muted note beside the name, e.g. why an inactive sponsor is not shown. */
    badge?: string | null;
}>();
</script>

<template>
    <li
        class="flex items-center gap-3 rounded-md border border-border bg-surface p-2"
    >
        <img
            v-if="option.logoUrl"
            :src="option.logoUrl"
            alt=""
            class="h-8 w-16 object-contain"
        />
        <span class="flex flex-1 flex-wrap items-center gap-2 text-sm">
            <span class="font-medium text-text">{{ option.name }}</span>
            <span
                v-if="badge"
                class="rounded-full bg-subtle px-2 py-0.5 text-xs text-text-muted"
            >
                {{ badge }}
            </span>
        </span>
        <slot name="actions" />
    </li>
</template>

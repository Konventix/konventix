<script setup lang="ts">
// Live client-side filter for the admin sidebar (ADR-0029), ported concept
// from LanCore's SidebarSearch. Typing only filters the menu and sends nothing
// (D-SRC-01); Enter or the button inside the field asks to search the content
// (#677), and the sidebar opens the palette.
import { Search, X } from '@lucide/vue';

const model = defineModel<string>({ default: '' });

const emit = defineEmits<{
    /** Enter in the field or a tap on its search button. */
    search: [];
}>();

/** Esc leaves the field: whatever was typed goes, and with it the menu filter. */
function leave(event: KeyboardEvent): void {
    // Esc during composition cancels the composition, nothing more.
    if (event.isComposing) {
        return;
    }

    model.value = '';
    (event.target as HTMLElement).blur();
}
</script>

<template>
    <form
        role="search"
        class="relative px-2 group-data-[collapsible=icon]:hidden"
        @submit.prevent="emit('search')"
    >
        <Search
            class="pointer-events-none absolute top-1/2 left-4 size-3.5 -translate-y-1/2 text-sidebar-foreground/60"
            aria-hidden="true"
        />
        <input
            v-model="model"
            data-console-search-field
            type="text"
            :placeholder="$t('Search admin…')"
            :aria-label="
                $t('Filter the menu, press Enter to search everything')
            "
            enterkeyhint="search"
            autocomplete="off"
            @keydown.esc="leave"
            class="h-7 w-full rounded-md border border-sidebar-border bg-sidebar-subtle/40 pr-14 pl-7 text-sm text-sidebar-foreground transition-colors outline-none placeholder:text-sidebar-foreground/50 focus-visible:border-sidebar-ring focus-visible:ring-1 focus-visible:ring-sidebar-ring"
        />
        <button
            v-if="model.length > 0"
            type="button"
            class="absolute top-1/2 right-9 -translate-y-1/2 rounded-sm p-0.5 text-sidebar-foreground/60 hover:text-sidebar-foreground"
            :aria-label="$t('Clear search')"
            @click="model = ''"
        >
            <X class="size-3.5" />
        </button>
        <button
            type="submit"
            data-test="search-everything-button"
            class="absolute top-1/2 right-3 -translate-y-1/2 rounded-sm bg-sidebar-primary p-1 text-sidebar-primary-foreground outline-none hover:bg-sidebar-primary/90 focus-visible:ring-2 focus-visible:ring-sidebar-ring"
            :aria-label="$t('Search everything')"
            :title="$t('Search everything')"
        >
            <Search class="size-3" aria-hidden="true" />
        </button>
    </form>
</template>

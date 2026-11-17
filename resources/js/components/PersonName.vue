<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/**
 * A person in the console (#788): the name, the `@username` beside it, and a
 * link to their account page where the viewer may open it. Every console page
 * that shows a person uses this (or `personLabel` for a table cell's text),
 * so a new page cannot forget the username. A missing username shows nothing
 * extra, a missing name falls back to the username, then to `fallback`.
 */
withDefaults(
    defineProps<{
        name?: string | null;
        username?: string | null;
        /** The account page; null where the viewer may not open it. */
        href?: string | null;
        /** Shown when neither a name nor a username is known. */
        fallback?: string | null;
    }>(),
    { name: null, username: null, href: null, fallback: null },
);
</script>

<template>
    <span class="inline-flex flex-wrap items-baseline gap-x-1">
        <template v-if="name || username">
            <component
                :is="href ? Link : 'span'"
                v-if="name"
                :href="href ?? undefined"
                :class="href ? 'underline-offset-2 hover:underline' : ''"
                data-testid="person-name"
            >
                {{ name }}
            </component>
            <span
                v-if="username"
                class="text-text-muted"
                data-testid="person-username"
            >
                @{{ username }}
            </span>
        </template>
        <span v-else-if="fallback" class="text-text-muted">{{ fallback }}</span>
    </span>
</template>
